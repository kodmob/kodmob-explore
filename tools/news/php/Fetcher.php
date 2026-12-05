<?php

namespace Kodmob\News;

use App\Core\Content\Locales;
use App\Core\Exceptions\DomainException;
use App\Core\Support\Clock;
use App\Core\Support\HtmlSanitizer;
use App\Modules\Blog\BlogPosts;
use App\Modules\Media\MediaLibrary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Kaynaklardan blog yazısı üretir.
 *
 * - Kaynak başına bir çalışmada en çok `per_run` yeni haber (en yeniden); zaten alınanlar (özgün bağlantı) ve aynı
 *   başlıklı yazısı olanlar atlanır. Bu yüzden yarım kalan çalışma kaldığı yerden sürer, ayrıca imleç tutulmaz.
 * - Aynı kaynak aynı anda iki kez çekilmez (kilit; elle "Şimdi çek" ile saatlik görev çakışırsa).
 * - İçerik temizlenir (HtmlSanitizer), kaynağın gömdüğü paragraflar silinir, gövdedeki dış görseller çıkar (site CSP'si
 *   yalnızca kendi görsellerini gösterir); kapak görseli Medya'ya indirilir (alt metni başlık).
 * - Her çalışma `news_runs`'a yazılır (son 200).
 */
final class Fetcher
{
    /** Saatlik görevin bir çalışmadaki süre bütçesi (saniye): paylaşımlı barındırmada isteğin süresi sınırlı. */
    private const BUDGET = 50;

    private const EXCERPT_WORDS = 60;

    public function __construct(private readonly Sources $sources = new Sources) {}

    /** Zamanlanmış görev: durdurulmamış bütün kaynaklar, en uzun süredir çekilmeyen önce. */
    public function runAll(string $trigger = 'cron'): array
    {
        $started = microtime(true);
        $results = [];
        foreach ($this->sources->active() as $source) {
            if (microtime(true) - $started > self::BUDGET) {
                break;
            }
            $results[] = $this->run($source, $trigger);
        }

        return $results;
    }

    /** @return array{source:string,created:int,skipped:int,reasons:array<string,int>,error:string} */
    public function run(array $source, string $trigger = 'manual'): array
    {
        $result = ['source' => $source['name'], 'created' => 0, 'skipped' => 0, 'reasons' => [], 'error' => ''];
        $lock = Cache::lock('news:source:'.$source['id'], 600);
        if (! $lock->get()) {
            $result['error'] = 'Bu kaynak şu anda başka bir çalışmada çekiliyor.';

            return $result;
        }
        try {
            foreach ($this->items($source) as $item) {
                if ($result['created'] >= $source['per_run']) {
                    break;
                }
                $outcome = $this->import($source, $item);
                if ($outcome === 'created') {
                    $result['created']++;
                } else {
                    $result['skipped']++;
                    $result['reasons'][$outcome] = ($result['reasons'][$outcome] ?? 0) + 1;
                }
            }
        } catch (DomainException $e) {
            $result['error'] = $e->getMessage();
        } catch (\Throwable $e) {
            report($e);
            $result['error'] = 'Beklenmeyen hata: '.mb_substr($e->getMessage(), 0, 200);
        } finally {
            $lock->release();
        }
        $this->log($source, $trigger, $result);

        return $result;
    }

    /**
     * Kaydetmeden önizleme: kaynağın ilk haberleri ve (varsa) ilk haberin sayfasından okunan gövde.
     *
     * @return array{items:list<array<string,mixed>>,sample:array{html:string,image:string}|null}
     */
    public function test(array $source): array
    {
        $items = array_slice($this->items($source), 0, 6);
        $sample = null;
        if ($items && $this->needsDetail($source, $items[0])) {
            $sample = $this->detail($source, $items[0]);
            $sample['html'] = mb_substr(FeedReader::text($sample['html']), 0, 400);
        }

        return [
            'items' => array_map(static fn ($i) => ['title' => $i['title'], 'link' => $i['link'], 'image' => $i['image'], 'date' => $i['date'], 'categories' => $i['categories'],
                'text' => mb_substr(FeedReader::text($i['html']), 0, 180)], $items),
            'sample' => $sample,
        ];
    }

    /** Kaynaktan alınmış yazıları çöpe taşır (blogun Silinenler'inden geri alınabilir); kaynak kaydı kalır. */
    public function deletePosts(int $sourceId): int
    {
        $posts = app(BlogPosts::class);
        $count = 0;
        foreach (DB::table('news_items')->where('source_id', $sourceId)->whereNotNull('post_id')->pluck('post_id') as $postId) {
            try {
                $posts->delete((int) $postId);
                $count++;
            } catch (\Throwable) {
                // yazı zaten silinmiş
            }
        }
        DB::table('news_items')->where('source_id', $sourceId)->update(['post_id' => null]);

        return $count;
    }

    // ------------------------------------------------------------------ okuma

    /** @return list<array<string,mixed>> en yeni önce */
    private function items(array $source): array
    {
        $body = NewsHttp::get($source['url']);
        $items = $source['type'] === 'page'
            ? FeedReader::listPage($body, $source['url'], $source['selectors'])
            : FeedReader::feed($body, $source['url']);
        $items = array_values(array_filter($items, static fn ($i) => $i['title'] !== '' && $i['link'] !== ''));
        usort($items, static fn ($a, $b) => strcmp((string) $b['date'], (string) $a['date']));

        return $items;
    }

    private function needsDetail(array $source, array $item): bool
    {
        return ($source['selectors']['body'] ?? '') !== '' || ($source['type'] === 'page' && trim($item['html']) === '');
    }

    /** @return array{html:string,image:string} */
    private function detail(array $source, array $item): array
    {
        return FeedReader::detail(NewsHttp::get($item['link']), $item['link'], $source['selectors']);
    }

    // ------------------------------------------------------------------ yazma

    /** @return string 'created' | 'duplicate' | 'blacklisted' | 'empty' | 'fetch_error' | 'insert_failed' */
    private function import(array $source, array $item): string
    {
        $hash = sha1($item['link']);
        if (DB::table('news_items')->where('link_hash', $hash)->exists()) {
            return 'duplicate';
        }
        $blacklist = array_map(static fn ($c) => mb_strtolower($c, 'UTF-8'), $source['blacklist']);
        $categories = array_map(static fn ($c) => mb_strtolower($c, 'UTF-8'), $item['categories']);
        // Haberin BÜTÜN kategorileri kara listedeyse alınmaz (bir tanesi bile değilse gerçek haber olabilir).
        if ($blacklist && $categories && ! array_diff($categories, $blacklist)) {
            $this->remember($source, $item, null);

            return 'blacklisted';
        }
        $locale = Locales::default();
        if (DB::table('posts')->whereNull('deleted_at')->where('locale', $locale)->where('title', $item['title'])->exists()) {
            $this->remember($source, $item, null);

            return 'duplicate';
        }
        if ($this->needsDetail($source, $item)) {
            try {
                $detail = $this->detail($source, $item);
            } catch (DomainException) {
                return 'fetch_error';
            }
            $item['html'] = $detail['html'] !== '' ? $detail['html'] : $item['html'];
            $item['image'] = $item['image'] !== '' ? $item['image'] : $detail['image'];
        }
        $html = $this->clean($item['html'], $source['remove']);
        if (FeedReader::text($html) === '') {
            return 'empty';
        }
        $excerpt = self::excerpt($html, 40);
        $html = $source['content'] === 'excerpt'
            ? '<p>'.e(self::excerpt($html, self::EXCERPT_WORDS)).'</p>'.self::footer('Haberin devamı', $source['name'], $item['link'])
            : $html.self::footer('Haber kaynağı', $source['name'], $item['link']);
        $input = [
            'title' => mb_substr($item['title'], 0, 250), 'locale' => $locale, 'excerpt' => mb_substr($excerpt, 0, 400), 'html' => $html,
            'cover' => $item['image'] !== '' ? $this->cover($item['image'], $item['title'], $locale) : 0,
            'category' => $source['category'], 'status' => $source['publish'] ? 'publish' : 'draft',
            'date' => $item['date'] && $item['date'] <= Clock::now() ? str_replace(' ', 'T', substr($item['date'], 0, 16)) : '',
        ];
        try {
            $postId = app(BlogPosts::class)->save(null, $input);
        } catch (\Throwable $e) {
            report($e);

            return 'insert_failed';
        }
        $this->remember($source, $item, $postId);

        return 'created';
    }

    /** Gövde: güvenli HTML, kaynağın gömdüğü paragraflar ve dış görseller çıkar, boş paragraflar silinir. */
    private function clean(string $html, array $remove): string
    {
        $html = HtmlSanitizer::clean($html);
        foreach ($remove as $phrase) {
            $html = preg_replace('#<p[^>]*>(?:(?!</p>).)*?'.preg_quote($phrase, '#').'(?:(?!</p>).)*?</p>#siu', '', $html) ?? $html;
        }
        // Site CSP'si dış görsel göstermez: gövdedeki görseller (ve boş kalan figure) çıkar; kapak ayrıca indirilir.
        $html = preg_replace(['#<figure\b[^>]*>.*?</figure>#si', '#<img\b[^>]*>#i'], '', $html) ?? $html;
        $html = preg_replace('#<(p|div|span)>\s*(?:&nbsp;|\s|<br\s*/?>)*</\1>#i', '', $html) ?? $html;

        return trim($html);
    }

    private static function excerpt(string $html, int $words): string
    {
        $text = FeedReader::text(str_replace('</p>', '</p> ', $html));
        $parts = preg_split('/\s+/u', $text) ?: [];

        return count($parts) > $words ? implode(' ', array_slice($parts, 0, $words)).'…' : $text;
    }

    private static function footer(string $label, string $name, string $link): string
    {
        return '<p><strong>'.e($label).':</strong> <a href="'.e($link).'" target="_blank" rel="noopener noreferrer nofollow">'.e($name !== '' ? $name : $link).'</a></p>';
    }

    /** Kapak görseli Medya'ya (alt metni bütün dillerde başlık); indirilemezse kapaksız. */
    private function cover(string $url, string $title, string $locale): int
    {
        $tmp = tempnam(sys_get_temp_dir(), 'kmnews');
        try {
            file_put_contents($tmp, NewsHttp::get($url, NewsHttp::IMAGE_BYTES));
            $library = app(MediaLibrary::class);
            $id = $library->storeFile($tmp, (pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME) ?: 'haber').'.img', 'news');
            MediaLibrary::saveAlts($id, array_fill_keys(Locales::all(), mb_substr($title, 0, 200)) + [$locale => mb_substr($title, 0, 200)]);

            return $id;
        } catch (\Throwable) {
            return 0;
        } finally {
            @unlink($tmp);
        }
    }

    private function remember(array $source, array $item, ?int $postId): void
    {
        DB::table('news_items')->insertOrIgnore([
            'source_id' => $source['id'] ?: null, 'link' => mb_substr($item['link'], 0, 500), 'link_hash' => sha1($item['link']),
            'post_id' => $postId, 'created_at' => Clock::now(),
        ]);
    }

    private function log(array $source, string $trigger, array $result): void
    {
        DB::table('news_runs')->insert([
            'source_id' => $source['id'] ?: null, 'source_name' => $source['name'], 'trigger' => $trigger,
            'created' => $result['created'], 'skipped' => $result['skipped'],
            'reasons' => json_encode($result['reasons']), 'error' => mb_substr($result['error'], 0, 500), 'created_at' => Clock::now(),
        ]);
        $keep = DB::table('news_runs')->orderByDesc('id')->skip(200)->value('id');
        if ($keep) {
            DB::table('news_runs')->where('id', '<=', $keep)->delete();
        }
        if ($source['id']) {
            $this->sources->stamp((int) $source['id'], $result['error'] !== '' ? 'Hata: '.$result['error'] : sprintf('%d yeni, %d atlandı', $result['created'], $result['skipped']));
        }
    }
}
