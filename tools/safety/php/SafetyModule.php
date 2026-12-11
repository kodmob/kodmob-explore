<?php

namespace Kodmob\Safety;

use App\Core\Database\BackupPart;
use App\Core\Hooks\Boots;
use App\Core\Hooks\ErasesPersonalData;
use App\Core\Hooks\ProvidesBackup;
use App\Core\Hooks\ProvidesCapabilities;
use App\Core\Hooks\ProvidesPersonalData;
use App\Core\Module;
use App\Core\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * Engelleme ve şikâyet paketi (6.0 aşama 3g3, K62): Site üyeliği paketinin engel ve şikâyeti kişiye (`users`)
 * taşındı. Kişi app'te Hesabım › Engellediklerim'de engeller ve kaldırır; araçlar (Mesajlar, Sosyal) `Blocks::between()`
 * ile sorar, şikâyet edilebilen içeriklerini `Reports::subject()` ile verir. Site yönetimi Gelenler › Şikâyetler'den
 * karar verir. Eski tablolar (`member_blocks`, `member_reports`) migration'la kopyalanır.
 */
final class SafetyModule extends Module implements Boots, ErasesPersonalData, ProvidesBackup, ProvidesCapabilities, ProvidesPersonalData
{
    public function capabilities(): array
    {
        return [
            Reports::MODERATE => ['label' => 'Şikâyetleri görme ve karar verme (içeriği kaldırma, kişiyi kapatma)', 'group' => 'Yönetim'],
        ];
    }

    public function boot(): void
    {
        // Profil şikâyet edilebilir (görünen ad, kullanıcı adı, profildeki "hakkında"); karar "kişiyi kapat".
        Reports::subject('user', 'Profil', static function (int $id, int $reporter): ?array {
            $row = DB::table('users')->where('id', $id)->where('status', 'active')->first(['id', 'display_name', 'username', 'profile']);
            if ($row === null) {
                return null;
            }
            $about = (string) ((json_decode((string) $row->profile, true) ?: [])['about'] ?? '');

            return ['excerpt' => trim(sprintf("%s (@%s)\n%s", $row->display_name ?: $row->username, $row->username, $about)), 'target' => (int) $row->id];
        });
    }

    /** Engeller ve şikâyetler kişisel veri: indirilen yedeğe ayrıca seçilerek girer. */
    public function backup(): array
    {
        return [new BackupPart('safety', 'Engelleme ve şikâyet', ['safety_blocks', 'safety_reports'], personal: true)];
    }

    /** Kişinin engelledikleri ve gönderdiği şikâyetler (şikâyet edildiği kayıtlar değil: onlar moderasyonun). */
    public function personalData(int $userId): array
    {
        return [
            'blocked' => array_map(static fn (array $b) => ['username' => $b['username'], 'created_at' => $b['created_at']], Blocks::list($userId)),
            'reports' => DB::table('safety_reports')->where('reporter_id', $userId)->orderBy('id')
                ->get(['subject_type', 'reason', 'note', 'status', 'created_at'])
                ->map(static fn ($r) => ['type' => (string) $r->subject_type, 'reason' => (string) $r->reason, 'note' => (string) $r->note,
                    'status' => (string) $r->status, 'created_at' => Clock::atom((string) $r->created_at)])->all(),
        ];
    }

    public function erasePersonalData(int $userId): void
    {
        Reports::erase($userId);
    }
}
