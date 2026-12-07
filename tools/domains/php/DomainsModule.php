<?php

namespace Kodmob\Domains;

use App\Core\Activity\EventGroups;
use App\Core\Database\BackupPart;
use App\Core\Hooks\Boots;
use App\Core\Hooks\ProvidesBackup;
use App\Core\Hooks\ProvidesBadges;
use App\Core\Hooks\ProvidesCapabilities;
use App\Core\Hooks\ProvidesEvents;
use App\Core\Hooks\ProvidesSettings;
use App\Core\Hooks\ProvidesWidgets;
use App\Core\Hooks\Schedules;
use App\Core\Module;
use App\Core\Records\RecordKinds;
use App\Core\Settings\SettingDefinition;
use App\Modules\Jarvis\Skills\SkillRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Kodmob\Domains\Jobs\Job;
use Kodmob\Domains\Jobs\JobRunner;
use Kodmob\Domains\Skills\DomainCheckSkill;
use Kodmob\Domains\Skills\DomainResultsSkill;
use Kodmob\Domains\Skills\DomainScanSkill;
use Kodmob\Domains\Skills\DomainView;
use Kodmob\Domains\Skills\JobStatusSkill;

/**
 * Domain arama (Kodmob paketi `domains`): anlık kontrol, uzun taramalar (2–3 karakter tam, 4–5 karakter kalıp,
 * jenerik kelime, liste, domain hilesi), sonuçlar. Boşluk DNS (DoH) ön elemesi + kayıt kuruluşunun RDAP servisiyle
 * belirlenir; ikisi de ücretsiz ve anahtarsız. Uzun işler Jobs/ (zamanlanmış görev + açık panel, kaldığı yerden).
 * Jarvis açıksa araçlarını ve kurallarını ona ekler (yetkisi `km_use_domains`); Jarvis olmadan da çalışır.
 */
final class DomainsModule extends Module implements Boots, ProvidesBackup, ProvidesBadges, ProvidesCapabilities, ProvidesEvents, ProvidesSettings, ProvidesWidgets, Schedules
{
    public const USE = 'km_use_domains';

    public const RDAP_CONCURRENCY = 'domains.rdap_concurrency';

    /** Canlı şerit: iş ilerleyince açık paneller (menü rozeti, sonuçlar) tazelenir. */
    public const PULSE = 'domain_job';

    /** Domain durumunun adı ve tonu (panelde `defineStatus('domain')` aynı; Jarvis kartı ve Genel bakış sunucudan). */
    public const DOMAIN_STATUS = [
        'available' => ['Boş', 'success'], 'expiring' => ['Düşüyor', 'warning'], 'taken' => ['Kayıtlı', 'neutral'],
        'unknown' => ['Belirsiz', 'info'], 'invalid' => ['Geçersiz', 'danger'],
    ];

    /** Tarama işinin durumu (panelde `defineStatus('domain-job')`). */
    public const JOB_STATUS = [
        Job::QUEUED => ['Sırada', 'info'], Job::RUNNING => ['Çalışıyor', 'primary'], Job::PAUSED => ['Duraklatıldı', 'warning'],
        Job::DONE => ['Bitti', 'success'], Job::FAILED => ['Hata', 'danger'], Job::CANCELLED => ['Durduruldu', 'neutral'],
    ];

    /** @return array{label:string,tone:string} */
    public static function badge(string $kind, ?string $value): array
    {
        [$label, $tone] = ($kind === 'job' ? self::JOB_STATUS : self::DOMAIN_STATUS)[(string) $value] ?? [(string) $value, 'neutral'];

        return ['label' => $label, 'tone' => $tone];
    }

    public function capabilities(): array
    {
        return [self::USE => ['label' => 'Domain arama ve tarama', 'group' => 'Jarvis', 'roles' => ['sales']]];
    }

    /** Menüde Domain arama'nın yanında süren tarama sayısı; iş ilerleyince tazelenir. */
    public function badges(): array
    {
        return ['domains' => ['can' => self::USE, 'pulse' => self::PULSE,
            'count' => static fn (): int => DB::table('domain_jobs')->whereIn('status', [Job::QUEUED, Job::RUNNING, Job::PAUSED])->count()]];
    }

    /** Genel bakış: süren domain taramaları. */
    public function widgets(): array
    {
        return [
            ['key' => 'domains', 'label' => 'Domain taramaları', 'icon' => 'globe', 'type' => 'list', 'size' => 'md', 'order' => 60, 'can' => self::USE,
                'link' => ['route' => 'domains', 'label' => 'Domain arama'], 'description' => 'Süren domain taramaları ve ilerlemeleri.',
                'data' => static fn (): array => [
                    'empty' => 'Süren tarama yok. Domain aramada kısa adları tarayabilirsiniz.',
                    'items' => array_map(static fn ($job) => [
                        'title' => (string) $job['title'],
                        'meta' => sprintf('%%%s · %s boş / %s', DomainView::number((float) $job['progress'], 1), DomainView::number((int) $job['found']), DomainView::number((int) $job['processed'])),
                        'badge' => array_values(self::badge('job', (string) $job['status'])),
                        'route' => 'domains', 'params' => ['job' => $job['id']],
                    ], array_map(static fn (Job $job) => $job->toArray(), (new JobRunner)->repository()->active())),
                ]],
        ];
    }

    public function settings(): array
    {
        return [
            new SettingDefinition(self::RDAP_CONCURRENCY, 'int', 2, 'RDAP eşzamanlılığı', 'Domain arama',
                'Kayıt kuruluşuna aynı anda gönderilen sorgu sayısı. Yüksek değer hızlandırır ama hız sınırına takılma riski artar.', 1, 6),
        ];
    }

    public function events(): array
    {
        $actions = ['pause' => 'Duraklatıldı', 'resume' => 'Sürdürüldü', 'cancel' => 'İptal edildi', 'retry' => 'Belirsizler yeniden deneniyor', 'verify' => 'Boşlar yeniden doğrulanıyor'];

        return [
            'domains.job_finished' => ['Domain taraması bitti', 'success', static fn ($p) => sprintf('%s · %s boş / %s', $p['title'] ?? '', $p['found'] ?? 0, $p['processed'] ?? 0)],
            'domains.scan_started' => ['Domain taraması başladı', 'primary', static fn ($p) => (string) ($p['title'] ?? '')],
            'domains.job_controlled' => ['Domain taraması', 'neutral', static fn ($p) => $actions[$p['action'] ?? ''] ?? ''],
            'domains.job_deleted' => ['Domain taraması silindi', 'danger'],
            'domains.checked' => ['Domain kontrol edildi', 'neutral', static fn ($p) => implode(', ', array_slice((array) ($p['names'] ?? []), 0, 8))],
        ];
    }

    /** Taramalar ve sonuçları (yeniden üretilebilir; kişisel veri yok). */
    public function backup(): array
    {
        return [new BackupPart('domains', 'Domain taramaları ve sonuçları', ['domain_jobs', 'domain_results'])];
    }

    public function boot(): void
    {
        // İşlem Geçmişi'nde iş kaydının bağlantısı ve canlı tablo (silinenlere girmez: purge yok).
        RecordKinds::define('domain_job', 'Domain taraması', table: 'domain_jobs', view: self::USE, delete: self::USE,
            route: 'domains', id: 'job', module: 'domains');
        EventGroups::define('domains', 'Domain arama', ['domains.'], [self::USE]);
        SkillRegistry::requires(self::USE, new DomainCheckSkill, new DomainScanSkill, new JobStatusSkill, new DomainResultsSkill);
        SkillRegistry::guide('domains', <<<'TXT'
Domain arama kuralları:
- Bir adın boş olduğunu yalnızca araç sonucuna dayanarak söyle; asla tahmin etme. "available" = kayıt kuruluşunda kaydı yok (yine de kayıt anında premium/ayrılmış olabilir, bunu belirt). "expiring" = kayıtlı ama silinme sürecinde ya da süresi geçmiş; düşebilir, takip edilmeli. "unknown" = doğrulanamadı.
- Tek karakterli adlar ve kayıt kuruluşunun ayırdığı adlar (.si'de rs, si, 112, 113) alınamaz; önermeyin.
- Büyük taramadan önce kaç aday çıkacağını ve yaklaşık süreyi söyle; 1.000.000 adayı aşan isteklerde daraltmayı öner (ör. yalnızca harf, örneklem sınırı).
- Tarama başlatınca iş numarasını ve panel bağlantısını ver; sonuçlar panelde Domain arama ekranında canlı görünür, bitince bildirim gelir.
- Ad önerirken kısa, okunuşu kolay, Türkçe ve İngilizce'de olumsuz anlamı olmayan adları seç; önerdiğin adları domain_check ile doğrulamadan "boş" diye sunma.
TXT);
        JobRunner::register(new DomainScanHandler);
    }

    public function schedule(Schedule $schedule): void
    {
        $schedule->call(static fn () => JobRunner::cron())->name('domains:tick')->everyMinute()->withoutOverlapping(5);
    }
}
