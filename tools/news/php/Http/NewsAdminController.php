<?php

namespace Kodmob\News\Http;

use App\Core\Activity\Activity;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use App\Core\Support\Clock;
use App\Core\Support\SiteManifest;
use App\Modules\Blog\BlogModule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Kodmob\News\Fetcher;
use Kodmob\News\Sources;

/**
 * Haber kaynakları paneli (`km_manage_news`):
 *
 *   GET    /admin/news/sources            kaynaklar, türler, hazır ayarlar, blog kategorileri, son çalışmalar
 *   POST   /admin/news/sources            ekle · PUT /sources/{id} · DELETE /sources/{id}
 *   POST   /admin/news/sources/{id}/pause (durdur / sürdür) · /fetch (şimdi çek) · /delete-posts (yazılarını sil)
 *   POST   /admin/news/test               kaydetmeden önizleme (formdaki kaynak)
 *   DELETE /admin/news/runs               çalışma geçmişini temizle
 */
final class NewsAdminController extends Controller
{
    public function __construct(private readonly Sources $sources = new Sources) {}

    public static function sourceSchema(): Schema
    {
        return Schema::object([
            'name' => Field::string('Kaynağa bir ad verin (yazının sonundaki "Haber kaynağı" bu adla yazılır).')->max(120),
            'url' => Field::string('Adres https:// ile başlamalı.')->max(500)->pattern('#^https?://\S+$#i')->describe('RSS adresi ya da haber listesi sayfası.'),
            'type' => Field::enum(static fn () => array_keys(Sources::TYPES), 'Geçersiz kaynak türü.'),
            'category' => Field::string()->optional()->max(80)->describe('Blog kategorisi.'),
            'content' => Field::enum(static fn () => array_keys(Sources::CONTENT), 'Geçersiz içerik biçimi.')->optional(),
            'publish' => Field::boolean()->default(true)->describe('Kapalıysa taslak olarak gelir (yayınlamadan önce bakılır).'),
            'per_run' => Field::integer('Sayı 1 ile 20 arasında olmalı.')->optional()->min(1)->max(20),
            'blacklist' => Field::string()->optional()->max(2000)->multiline()->describe('Virgül ya da satırla: bu kategorilerden yalnız birine sahip haberler alınmaz.'),
            'remove' => Field::string()->optional()->max(2000)->multiline()->describe('Satır satır: bu ifadeyi içeren paragraflar silinir.'),
            'selectors' => Field::string()->optional()->max(4000)->describe('Sayfadan okuma seçicileri (JSON).'),
        ]);
    }

    public function index(): array
    {
        return [
            'items' => $this->sources->all(),
            'types' => self::options(Sources::TYPES),
            'contents' => self::options(Sources::CONTENT),
            'presets' => array_map(static fn ($k, $p) => ['value' => $k] + $p, array_keys(Sources::PRESETS), Sources::PRESETS),
            'categories' => self::options(SiteManifest::vocab(BlogModule::VOCAB)),
            'default_remove' => Sources::DEFAULT_REMOVE,
            'runs' => DB::table('news_runs')->orderByDesc('id')->limit(30)->get()->map(static fn ($r) => [
                'id' => (int) $r->id, 'source' => (string) $r->source_name, 'trigger' => (string) $r->trigger, 'created' => (int) $r->created,
                'skipped' => (int) $r->skipped, 'reasons' => json_decode((string) $r->reasons, true) ?: (object) [], 'error' => (string) $r->error,
                'at' => Clock::atom($r->created_at),
            ])->all(),
            'last_cron' => DB::table('news_runs')->where('trigger', 'cron')->max('created_at'),
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $source = $this->sources->save(null, $this->data($request));
        Activity::subject('news_source', $source['id'], $source['name']);

        return $this->created($source);
    }

    public function update(Request $request, int $id): array
    {
        $source = $this->sources->save($id, $this->data($request));
        Activity::subject('news_source', $id, $source['name']);

        return $source;
    }

    public function destroy(int $id): array
    {
        $source = $this->sources->delete($id);
        Activity::subject('news_source', $id, $source['name']);

        return ['deleted' => true];
    }

    public function pause(int $id): array
    {
        $source = $this->sources->pause($id, ! $this->sources->get($id)['paused']);
        Activity::subject('news_source', $id, $source['name']);

        return $source;
    }

    public function fetch(int $id): array
    {
        $source = $this->sources->get($id);
        $result = (new Fetcher($this->sources))->run($source, 'manual');
        Activity::subject('news_source', $id, $source['name']);
        Activity::with(['created' => $result['created']]);

        return $result;
    }

    public function test(Request $request): array
    {
        $row = Sources::row(Sources::normalize($this->data($request)) + ['id' => 0]);

        return (new Fetcher($this->sources))->test($row);
    }

    public function deletePosts(int $id): array
    {
        $source = $this->sources->get($id);
        $count = (new Fetcher($this->sources))->deletePosts($id);
        Activity::subject('news_source', $id, $source['name']);
        Activity::with(['count' => $count]);

        return ['deleted' => $count];
    }

    public function clearRuns(): array
    {
        DB::table('news_runs')->delete();

        return ['cleared' => true];
    }

    /** Şemadan geçmiş girdi; seçiciler JSON metni olarak gelir. */
    private function data(Request $request): array
    {
        $data = self::sourceSchema()->validate($this->input($request));
        $data['selectors'] = json_decode((string) ($data['selectors'] ?? ''), true) ?: [];

        return $data;
    }

    /** @param array<string,string> $map */
    private static function options(array $map): array
    {
        return array_map(static fn ($k, $v) => ['value' => (string) $k, 'label' => (string) $v], array_keys($map), $map);
    }
}
