<?php

namespace Kodmob\Orgs;

use App\Core\Database\BackupPart;
use App\Core\Hooks\ErasesPersonalData;
use App\Core\Hooks\ProvidesBackup;
use App\Core\Hooks\ProvidesPersonalData;
use App\Core\Hooks\ProvidesSettings;
use App\Core\Module;
use App\Core\Settings\SettingDefinition;
use Illuminate\Support\Facades\DB;

/**
 * Kurumlar paketi (6.0 aşama 3g2, K62–K63): Site üyeliği paketinin Kurumlar'ı kişiye (`users`) taşındı. Kişi app'te
 * Kurumlarım'dan (tanımın `app` sayfası) katılır ve kurumunu yönetir, site yönetimi Gelenler › Kurumlar'dan bütün
 * kurumları görür. Kişinin verisi (üyelikleri) Gizlilik › verimi indir'e girer, hesap silinirken sahiplik devredilir.
 * Eski tablolar (`member_orgs`…) migration'la kopyalanır; kurumun kısa adı (`slug`) aynı kalır.
 */
final class OrgsModule extends Module implements ErasesPersonalData, ProvidesBackup, ProvidesPersonalData, ProvidesSettings
{
    public function settings(): array
    {
        return [
            new SettingDefinition(Orgs::SETTING, 'string', 'admins', 'Kim kurum açar', 'Üyelik',
                'Kurumlar (oda, hastane, okul, ekip): kişiler sahip, yönetici ya da üye olarak bağlanır; araçlar kurumun yöneticisine ve üyesine app\'te ayrı sayfa verir. Kurumları yönetimde Gelenler › Kurumlar\'dan yönetirsiniz.',
                null, null, '', ['admins' => 'Yalnızca site yönetimi', 'members' => 'E-postası doğrulanmış kişiler de']),
        ];
    }

    /** Kurumlar ve üyelikleri kişisel veri: indirilen yedeğe ayrıca seçilerek girer. Davetler girmez (anahtar özeti). */
    public function backup(): array
    {
        return [new BackupPart('orgs', 'Kurumlar', ['orgs', 'org_members'], personal: true)];
    }

    public function personalData(int $userId): array
    {
        $rows = DB::table('org_members as m')->join('orgs as o', 'o.id', '=', 'm.org_id')->where('m.user_id', $userId)->orderBy('o.name')
            ->get(['o.name', 'm.role', 'm.title', 'm.created_at'])
            ->map(static fn ($r) => (array) $r)->all();

        return ['orgs' => $rows];
    }

    public function erasePersonalData(int $userId): void
    {
        Orgs::erase($userId);
    }
}
