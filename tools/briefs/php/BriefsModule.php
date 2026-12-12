<?php

namespace Kodmob\Briefs;

use App\Core\Activity\EventGroups;
use App\Core\Database\BackupPart;
use App\Core\Events\EventRecorded;
use App\Core\Hooks\Boots;
use App\Core\Hooks\ProvidesAiOverview;
use App\Core\Hooks\ProvidesBackup;
use App\Core\Hooks\ProvidesBadges;
use App\Core\Hooks\ProvidesCapabilities;
use App\Core\Hooks\ProvidesEvents;
use App\Core\Hooks\ProvidesLegal;
use App\Core\Hooks\ProvidesOverview;
use App\Core\Hooks\ProvidesSearch;
use App\Core\Hooks\ProvidesSettings;
use App\Core\Hooks\ProvidesWidgets;
use App\Core\Hooks\Schedules;
use App\Core\Http\ListQuery;
use App\Core\Module;
use App\Core\Records\RecordKinds;
use App\Core\Settings\SettingDefinition;
use App\Core\Settings\SettingsService;
use App\Core\Support\Clock;
use App\Modules\Account\AppUrl;
use App\Modules\Notifications\NotificationService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Kodmob\Briefs\Domain\Brief;
use Kodmob\Briefs\Repository\BriefRepository;
use Kodmob\Briefs\Service\PurgeBriefs;

/**
 * Proje brifi ve iletişim talepleri (Kodmob paketi `briefs`, temel yapı): kayıt, spam koruması, bildirim ve otomatik yanıt
 * e-postaları, panelde Gelenler › Talepler. Çekirdeğe kancalarla bağlanır: kayıt türü (Silinenler, canlı tablo, İşlem
 * Geçmişi), olay grubu (Tüm İşlemler), Genel bakış bölümü ve menü rozeti.
 */
final class BriefsModule extends Module implements Boots, ProvidesAiOverview, ProvidesBackup, ProvidesBadges, ProvidesCapabilities, ProvidesEvents, ProvidesLegal, ProvidesOverview, ProvidesSearch, ProvidesSettings, ProvidesWidgets, Schedules
{
    public const VIEW = 'km_view_briefs';

    public const MANAGE = 'km_manage_briefs';

    /** Talebi kalıcı silme (KVKK silme talebi). */
    public const DELETE = 'km_delete_briefs';

    public const NOTIFY_EMAIL = 'brief.notify_email';

    public const RETENTION_MONTHS = 'brief.retention_months';

    public function capabilities(): array
    {
        return [
            self::VIEW => ['label' => 'Talepleri görme', 'group' => 'Müşteriler', 'roles' => ['editor', 'sales']],
            self::MANAGE => ['label' => 'Talep durumunu değiştirme (okundu, arşiv)', 'group' => 'Müşteriler', 'roles' => ['sales']],
            self::DELETE => ['label' => 'Talebi kalıcı silme (KVKK silme talebi)', 'group' => 'Müşteriler'],
        ];
    }

    public function boot(): void
    {
        // Silinenler (kalıcı silme), canlı tablo ("yeni talep"), İşlem Geçmişi'nin bağlantısı.
        RecordKinds::define('brief', 'Talep', table: 'briefs', view: self::VIEW, delete: self::DELETE,
            purge: static fn (int $id): bool => (new PurgeBriefs)->one($id), route: 'briefs', created: ['brief.received'],
            module: 'briefs', aliases: ['briefs'], title: 'name', note: 'Talep sahibinin kişisel verisi silinir (KVKK silme talebi).',
            deleted: 'Talep kalıcı olarak silindi.');
        // Tüm İşlemler'de Talepler sekmesi; talepleri görebilen kendi bölümünün işlemlerini görür.
        EventGroups::define('crm', 'Talepler', ['brief.', 'briefs.'], [self::VIEW, self::MANAGE]);
        // Yeni talep: talepleri görebilenlere bildirim (zil + anlık).
        Event::listen(EventRecorded::class, static function (EventRecorded $recorded) {
            $event = $recorded->event;
            if ($event->type !== 'brief.received') {
                return;
            }
            $p = $event->payload;
            $services = implode(', ', (array) ($p['services'] ?? []));
            NotificationService::notifyCapable(
                self::VIEW,
                'brief.received',
                'Yeni talep: '.($p['name'] ?? 'Ziyaretçi'),
                trim(($p['company'] ?? '').($services ? ' · '.$services : ''), ' ·'),
                AppUrl::to('briefs', id: $event->subjectId),
                'success',
                ['brief_id' => $event->subjectId]
            );
        });
    }

    /** Genel bakış ucu (Jarvis'in site özeti de okur): yeni talep sayısı, son talepler (kişisel veri; yalnızca görebilene). */
    public function overview(\Closure $can): array
    {
        if (! $can(self::VIEW)) {
            return [];
        }
        $briefs = new BriefRepository;

        return ['briefs' => [
            'new' => $briefs->countByStatus(Brief::NEW),
            'latest' => $briefs->paginate(new ListQuery(1, 5, 'created_at', 'desc', '', []))->items,
        ]];
    }

    /**
     * Jarvis'in site özeti (yapay zekâ sağlayıcısına gider): yeni talep sayısı ve son taleplerin kişisel olmayan
     * alanları (tarih, hizmetler, bütçe, durum). Yetkisi olmayana (zamanlanmış işte kullanıcı yok) sayı 0.
     */
    public function aiOverview(\Closure $can): array
    {
        $briefs = $this->overview($can)['briefs'] ?? ['new' => 0, 'latest' => []];

        return ['briefs' => [
            'new' => $briefs['new'],
            'latest' => array_map(static fn ($b) => [
                'id' => $b['id'] ?? null,
                'date' => $b['created_at'] ?? null,
                'services' => $b['services'] ?? [],
                'budget' => $b['budget'] ?? null,
                'status' => $b['status'] ?? null,
            ], (array) $briefs['latest']),
        ]];
    }

    /** Menüde Talepler'in yanında yeni talep sayısı; yeni talep gelince tazelenir (canlı şerit `brief`). */
    public function badges(): array
    {
        return ['briefs' => ['can' => self::VIEW, 'count' => static fn (): int => (new BriefRepository)->countByStatus(Brief::NEW), 'pulse' => 'brief']];
    }

    /** Genel bakış: son talepler (kişisel veri; yalnızca talepleri görebilen). */
    public function widgets(): array
    {
        return [
            ['key' => 'briefs', 'surface' => 'app', 'label' => 'Talepler', 'icon' => 'inbox', 'type' => 'list', 'size' => 'md', 'order' => 30, 'can' => self::VIEW,
                'link' => ['route' => 'briefs', 'label' => 'Tümü'], 'description' => 'Son gelen talepler ve okunmayı bekleyenler.',
                'data' => static function () {
                    $repo = new BriefRepository;
                    $new = $repo->countByStatus(Brief::NEW);

                    return [
                        'note' => $new ? "{$new} yeni talep okunmayı bekliyor." : '',
                        'empty' => 'Henüz talep yok.',
                        'items' => array_map(static fn ($b) => [
                            'title' => (string) $b['name'], 'meta' => mb_substr((string) $b['message'], 0, 90), 'time' => Clock::local((string) $b['created_at']),
                            'badge' => $b['status'] === Brief::NEW ? ['Yeni', 'primary'] : null, 'route' => 'briefs', 'params' => ['id' => $b['id']],
                        ], $repo->paginate(new ListQuery(1, 5, 'created_at', 'desc', '', []))->items),
                    ];
                }],
        ];
    }

    public function backup(): array
    {
        return [new BackupPart('briefs', 'Talepler (iletişim ve teklif formları)', ['briefs'], personal: true)];
    }

    public function settings(): array
    {
        return [
            new SettingDefinition(self::NOTIFY_EMAIL, 'string', '', 'Bildirim e-postası', 'Talepler',
                'Yeni talepler bu adrese gelir. Boşsa yönetici hesabının e-postası kullanılır.'),
            new SettingDefinition(self::RETENTION_MONTHS, 'int', 24, 'Saklama süresi', 'Talepler',
                'Talepler bu süre sonunda her gün otomatik ve kalıcı olarak silinir. Gizlilik metinlerinde bu süre yazar (kaydedince sitede hemen güncellenir).', 1, 120, 'ay'),
        ];
    }

    public function legal(string $locale): array
    {
        return ['retention' => ['briefs' => SettingsService::instance()->int(self::RETENTION_MONTHS)]];
    }

    public function search(): array
    {
        return [new BriefSearch];
    }

    public function events(): array
    {
        return [
            'brief.received' => ['Yeni talep', 'success', static fn ($p) => sprintf('%s · %s', $p['name'] ?? '', implode(', ', (array) ($p['services'] ?? [])))],
            'brief.spam_blocked' => ['Spam talep engellendi', 'warning'],
            'brief.purged' => ['Süresi dolan talepler silindi', 'neutral', static fn ($p) => sprintf('%d talep · %d ay', $p['count'] ?? 0, $p['months'] ?? 0)],
            'brief.deleted' => ['Talep kalıcı olarak silindi', 'warning', static fn ($p) => '#'.($p['id'] ?? '')],
            // Panel işlemi (rota adı; İşlem Geçmişi)
            'briefs.status_changed' => ['Talep durumu değişti', 'neutral', static fn ($p) => ['read' => 'Okundu', 'archived' => 'Arşivlendi', 'reopen' => 'Arşivden alındı'][$p['status'] ?? ''] ?? ''],
        ];
    }

    public function schedule(Schedule $schedule): void
    {
        $schedule->call(static fn () => (new PurgeBriefs)->expired())->name('briefs:purge')->dailyAt('03:10');
    }
}
