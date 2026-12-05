<?php

namespace Kodmob\News;

use App\Core\Database\BackupPart;
use App\Core\Module;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/**
 * Haber kaynakları (Kodmob paketi `news`, blog'a takılı; docs/haberler-raporu.md): başka sitelerin haberleri bloga
 * yazı olarak gelir. RSS / Atom ya da RSS'i olmayan site için sayfadan okuma (seçicilerle); saatte bir çekilir,
 * panelden "Şimdi çek".
 */
final class NewsModule extends Module
{
    public const MANAGE = 'km_manage_news';

    public function capabilities(): array
    {
        return [
            self::MANAGE => ['label' => 'Haber kaynakları: kaynak ekleme ve haber çekme', 'group' => 'Blog'],
        ];
    }

    public function events(): array
    {
        $name = static fn ($p, $e) => $e->subjectLabel;

        return [
            'news.source_added' => ['Haber kaynağı eklendi', 'success', $name],
            'news.source_saved' => ['Haber kaynağı düzenlendi', 'neutral', $name],
            'news.source_deleted' => ['Haber kaynağı silindi', 'warning', $name],
            'news.source_paused' => ['Haber kaynağı durduruldu / sürdürüldü', 'neutral', $name],
            'news.fetched' => ['Haberler elle çekildi', 'primary', static fn ($p, $e) => trim($e->subjectLabel.' · '.($p['created'] ?? 0).' yeni', ' ·')],
            'news.posts_deleted' => ['Kaynağın haberleri silindi', 'danger', static fn ($p, $e) => trim($e->subjectLabel.' · '.($p['count'] ?? 0).' yazı', ' ·')],
            'news.log_cleared' => ['Haber çekme geçmişi temizlendi', 'neutral', static fn () => ''],
        ];
    }

    public function schemas(): array
    {
        return [
            'POST /v1/admin/news/sources' => [Http\NewsAdminController::class, 'sourceSchema'],
            'PUT /v1/admin/news/sources/{id}' => [Http\NewsAdminController::class, 'sourceSchema'],
            'POST /v1/admin/news/test' => [Http\NewsAdminController::class, 'sourceSchema'],
        ];
    }

    public function schedule(Schedule $schedule): void
    {
        $schedule->call(static fn () => (new Fetcher)->runAll('cron'))->name('news:fetch')->hourly()->withoutOverlapping(30);
    }

    public function backup(): array
    {
        // Kaynak ayarları ve hangi haberin alındığı (kopya denetimi); yazıların kendisi blogun yedeğinde.
        return [new BackupPart('news', 'Haber kaynakları ve çekilen haberlerin kaydı', ['news_sources', 'news_items', 'news_runs'])];
    }

    /** Genel bakış: bugün gelen haberler, son hata. */
    public function widgets(): array
    {
        return [
            ['key' => 'news', 'label' => 'Haber kaynakları', 'icon' => 'rss', 'type' => 'stats', 'size' => 'sm', 'order' => 42, 'can' => self::MANAGE,
                'link' => ['route' => 'news', 'label' => 'Haber kaynakları'],
                'data' => static function () {
                    $day = now()->subDay()->format('Y-m-d H:i:s');

                    return ['items' => [
                        ['label' => 'Son 24 saatte', 'value' => DB::table('news_items')->whereNotNull('post_id')->where('created_at', '>=', $day)->count(), 'sub' => 'yeni haber', 'route' => 'news'],
                        ['label' => 'Hatalı kaynak', 'value' => DB::table('news_sources')->where('paused', false)->where('last_result', 'like', 'Hata:%')->count(), 'route' => 'news'],
                    ]];
                }],
        ];
    }
}
