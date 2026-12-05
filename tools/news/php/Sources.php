<?php

namespace Kodmob\News;

use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * Haber kaynakları (`news_sources`). Tür `rss` (RSS / Atom) ya da `page` (RSS'i olmayan site: liste sayfasından
 * seçicilerle). İçerik `full` (haberin tamamı + "Haber kaynağı" bağlantısı) ya da `excerpt` (ilk paragraflar +
 * "Haberin devamı" bağlantısı). Kara liste: haberin bütün kategorileri listedeyse alınmaz. `remove`: içinde geçen
 * paragrafları silinecek ifadeler (kaynağın gövdeye gömdüğü "şunu da okuyun" satırları).
 */
final class Sources
{
    public const TYPES = ['rss' => 'RSS / Atom', 'page' => 'Sayfadan oku'];

    public const CONTENT = ['full' => 'Tam metin + kaynak bağlantısı', 'excerpt' => 'Özet + "devamı" bağlantısı'];

    /** Sayfadan okumanın seçicileri: liste (`item`, `link`, `title`, `image`, `date`) ve haber sayfası (`body`, `detail_image`). */
    public const SELECTORS = ['item', 'link', 'title', 'image', 'date', 'body', 'detail_image'];

    /** Hazır ayarlar: forma doldurulur, kişi değiştirebilir. */
    public const PRESETS = [
        'tarimorman' => [
            'label' => 'Tarım ve Orman Bakanlığı (haber arşivi)',
            'name' => 'Tarım ve Orman Bakanlığı', 'url' => 'https://www.tarimorman.gov.tr/haberarsivi', 'type' => 'page',
            'selectors' => [
                'item' => 'div.arsivdt-container', 'link' => 'a.ellipsis-3-line', 'title' => '', 'image' => 'img.card-img-top',
                'date' => '.arsivTarihGun, .arsivTarihAy, .arsivTarihYil', 'body' => '.itemBody > p', 'detail_image' => '.itemBody img[itemprop=image]',
            ],
        ],
    ];

    /** Haber sitelerinde sık görülen gömülü tanıtım paragrafı; her kaynağa güvenle uygulanır. */
    public const DEFAULT_REMOVE = ['Bu köşe yazısını da okuyabilirsiniz'];

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        $counts = DB::table('news_items')->whereNotNull('post_id')->groupBy('source_id')->selectRaw('source_id, COUNT(*) AS n')->pluck('n', 'source_id');

        return DB::table('news_sources')->orderBy('name')->get()->map(fn ($r) => self::row($r) + ['posts' => (int) ($counts[$r->id] ?? 0)])->all();
    }

    public function get(int $id): array
    {
        return self::row(DB::table('news_sources')->where('id', $id)->first() ?? throw NotFoundException::for('Haber kaynağı', $id));
    }

    /** @return list<array<string,mixed>> çekilecek kaynaklar (durdurulmamış) */
    public function active(): array
    {
        return DB::table('news_sources')->where('paused', false)->orderBy('last_run_at')->orderBy('id')->get()->map(fn ($r) => self::row($r))->all();
    }

    public function save(?int $id, array $data): array
    {
        $row = self::normalize($data) + ['updated_at' => Clock::now()];
        if ($id === null) {
            $id = (int) DB::table('news_sources')->insertGetId($row + ['created_at' => Clock::now()]);
        } else {
            $this->get($id);
            DB::table('news_sources')->where('id', $id)->update($row);
        }

        return $this->get($id);
    }

    /** Kaydı siler; çekilmiş yazılar blogda kalır (bağları boşalır). */
    public function delete(int $id): array
    {
        $source = $this->get($id);
        DB::table('news_sources')->where('id', $id)->delete();

        return $source;
    }

    public function pause(int $id, bool $paused): array
    {
        $this->get($id);
        DB::table('news_sources')->where('id', $id)->update(['paused' => $paused, 'updated_at' => Clock::now()]);

        return $this->get($id);
    }

    public function stamp(int $id, string $result): void
    {
        DB::table('news_sources')->where('id', $id)->update(['last_run_at' => Clock::now(), 'last_result' => mb_substr($result, 0, 190)]);
    }

    /** Formdan gelen kaynağı denetler ve kayda çevirir (kaydetmeden "Test et" de bunu kullanır). */
    public static function normalize(array $data): array
    {
        $type = (string) ($data['type'] ?? 'rss');
        $selectors = [];
        foreach (self::SELECTORS as $key) {
            $value = trim((string) ($data['selectors'][$key] ?? ''));
            if ($value !== '') {
                Selector::toXPath($value);   // desteklenmeyen seçici burada hata verir
                $selectors[$key] = $value;
            }
        }
        if ($type === 'page' && (empty($selectors['item']) || empty($selectors['link']))) {
            throw new DomainException('news_selectors', 'Sayfadan okumada en az haber kutusu ve bağlantı seçicisi gerekli.');
        }
        $list = static fn ($value) => array_values(array_unique(array_filter(array_map(static fn ($v) => trim((string) $v), is_array($value) ? $value : preg_split('/[\n,]+/', (string) $value)))));

        return [
            'name' => trim((string) $data['name']),
            'url' => trim((string) $data['url']),
            'type' => $type,
            'category' => (string) ($data['category'] ?? ''),
            'content' => ($data['content'] ?? 'full') === 'excerpt' ? 'excerpt' : 'full',
            'publish' => (bool) ($data['publish'] ?? true),
            'per_run' => max(1, min(20, (int) ($data['per_run'] ?? 0) ?: 5)),
            'blacklist' => json_encode($list($data['blacklist'] ?? []), JSON_UNESCAPED_UNICODE),
            'remove' => json_encode($list($data['remove'] ?? self::DEFAULT_REMOVE), JSON_UNESCAPED_UNICODE),
            'selectors' => json_encode($selectors, JSON_UNESCAPED_UNICODE),
        ];
    }

    /** Kayıt ya da normalize() çıktısı → panelin ve çekicinin gördüğü biçim. */
    public static function row(object|array $r): array
    {
        $r = (object) $r;
        $decode = static fn ($v) => is_array($v) ? $v : (json_decode((string) $v, true) ?: []);

        return [
            'id' => (int) ($r->id ?? 0), 'name' => (string) $r->name, 'url' => (string) $r->url, 'type' => (string) $r->type,
            'category' => (string) $r->category, 'content' => (string) $r->content, 'publish' => (bool) $r->publish,
            'paused' => (bool) ($r->paused ?? false), 'per_run' => (int) $r->per_run,
            'blacklist' => $decode($r->blacklist ?? []), 'remove' => $decode($r->remove ?? []), 'selectors' => $decode($r->selectors ?? []),
            'last_run_at' => isset($r->last_run_at) ? Clock::atom($r->last_run_at) : null, 'last_result' => (string) ($r->last_result ?? ''),
        ];
    }
}
