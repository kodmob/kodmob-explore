<?php

namespace Kodmob\Members;

use App\Core\Content\ContentExpired;
use App\Core\Content\ContentReviewed;
use App\Core\Content\ContentType;
use App\Core\Content\Owners;
use App\Core\Content\Types;
use App\Core\Database\BackupPart;
use App\Core\Events\EventRecorded;
use App\Core\Module;
use App\Core\Modules;
use App\Core\Settings\SettingDefinition;
use App\Core\Support\Clock;
use App\Core\Support\PanelUrl;
use App\Core\Support\SiteManifest;
use App\Modules\Commerce\CommerceText;
use App\Modules\Content\PageData;
use App\Modules\Media\MediaUsage;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Site üyeliği (isteğe bağlı araç `members`): ziyaretçi üye olur, girer, siparişlerini görür, hesabını siler; Google
 * ile giriş isteğe bağlı. Site sayfası `/hesap/` (kodmob-frontend pages/account), uçlar MembersController, panelde
 * Gelenler › Üyeler (AdminMembersController). Sipariş durumu değişince üyenin anlık bildirim açık cihazlarına gider.
 * Üyenin içerik girmesi (memberEntry türleri, "Kayıtlarım"): MemberContent; onay bekleyenler Genel bakış kartında, onay
 * / ret ve süre dolumu üyenin cihazlarına anlık bildirim.
 */
final class MembersModule extends Module
{
    public const VIEW = 'km_view_members';

    public const MANAGE = 'km_manage_members';

    public function schemas(): array
    {
        return [
            'PUT /v1/members/me' => [MembersController::class, 'profileSchema'],
            'POST /v1/members/unlink' => [MembersController::class, 'unlinkSchema'],
            'POST /v1/members/notifications/read' => [MembersController::class, 'readSchema'],
            'POST /v1/members/phone/verify' => [MembersController::class, 'codeSchema'],
            'POST /v1/members/forgot/sms' => [MembersController::class, 'phoneSchema'],
            'POST /v1/members/phone/start' => [MembersController::class, 'phoneSchema'],
            'POST /v1/members/phone/enter' => [MembersController::class, 'phoneEnterSchema'],
            'POST /v1/members/reset/sms' => [MembersController::class, 'resetSmsSchema'],
            'POST /v1/members/blocks' => [MemberSafetyController::class, 'blockSchema'],
            'POST /v1/members/reports' => [MemberSafetyController::class, 'reportSchema'],
            'POST /v1/admin/member-reports/{id}' => [AdminReportsController::class, 'resolveSchema'],
            'POST /v1/members/content/{type}' => [MemberContentController::class, 'schema'],
            'PUT /v1/members/content/{type}/{id}' => [MemberContentController::class, 'schema'],
            'POST /v1/members/orgs' => [OrgsController::class, 'nameSchema'],
            'PUT /v1/members/orgs/{id}' => [OrgsController::class, 'nameSchema'],
            'POST /v1/members/orgs/accept' => [OrgsController::class, 'acceptSchema'],
            'POST /v1/members/orgs/decline' => [OrgsController::class, 'acceptSchema'],
            'POST /v1/members/orgs/{id}/invites' => [OrgsController::class, 'inviteSchema'],
            'PUT /v1/members/orgs/{id}/members/{member}' => [OrgsController::class, 'memberSchema'],
            'POST /v1/admin/member-orgs' => [AdminOrgsController::class, 'createSchema'],
            'POST /v1/admin/member-orgs/{id}/invites' => [OrgsController::class, 'inviteSchema'],
            'PUT /v1/admin/member-orgs/{id}/members/{member}' => [OrgsController::class, 'memberSchema'],
        ];
    }

    public function capabilities(): array
    {
        return [
            self::VIEW => ['label' => 'Üyeleri görme', 'group' => 'Üyelik'],
            self::MANAGE => ['label' => 'Üyeleri yönetme (kapatma, silme)', 'group' => 'Üyelik'],
            MemberReports::MODERATE => ['label' => 'Şikâyetleri görme ve karar verme (içeriği kaldırma, üyeyi kapatma)', 'group' => 'Üyelik'],
        ];
    }

    public function settings(): array
    {
        return [
            new SettingDefinition(GoogleLogin::CLIENT_ID, 'string', '', 'Google istemci kimliği', 'Üyelik',
                'Google ile giriş için (Google Cloud Console › Kimlik bilgileri › OAuth istemcisi, Web uygulaması). Yetkili yönlendirme adresi: <site>/api/v1/members/google/callback. Boşsa yalnızca e-posta ile üyelik.'),
            new SettingDefinition(GoogleLogin::CLIENT_SECRET, 'string', '', 'Google istemci sırrı', 'Üyelik',
                'OAuth istemcisinin sırrı; mühürlü saklanır, bir daha gösterilmez.', null, null, '', [], 'secret'),
            new SettingDefinition(AppleLogin::CLIENT_ID, 'string', '', 'Apple Services ID', 'Üyelik',
                'Apple ile giriş için (Apple Developer › Identifiers › Services IDs; ör. com.ornek.giris). Dönüş adresi: <site>/api/v1/members/apple/callback (https). Dört alan da doluysa giriş formunda görünür.'),
            new SettingDefinition(AppleLogin::TEAM_ID, 'string', '', 'Apple Team ID', 'Üyelik', 'Apple Developer hesabınızın 10 karakterlik takım kimliği.'),
            new SettingDefinition(AppleLogin::KEY_ID, 'string', '', 'Apple Key ID', 'Üyelik', '"Sign in with Apple" yetkili anahtarın kimliği (Keys).'),
            new SettingDefinition(AppleLogin::PRIVATE_KEY, 'string', '', 'Apple özel anahtarı (.p8)', 'Üyelik',
                'İndirilen .p8 dosyasının içeriği (PEM: "BEGIN PRIVATE KEY" satırıyla başlar); mühürlü saklanır, bir daha gösterilmez.', null, null, '', [], 'secret'),
            new SettingDefinition(MemberContent::REVIEW, 'bool', true, 'Üye kayıtları onaydan geçsin', 'Üyelik',
                'Üyenin eklediği ya da düzenlediği kayıt (ilan, gönderi) panelde onaylanınca yayına girer. Kapalıysa doğrudan yayına girer (türün kendi kuralı önce gelir).'),
            new SettingDefinition(MemberContent::MEDIA_LIMIT, 'int', 100, 'Üye başına görsel', 'Üyelik',
                'Bir üyenin yükleyebileceği en çok görsel sayısı (her biri en çok 10 MB).', 0, 5000, 'görsel'),
            new SettingDefinition(MemberProfile::SHOW_CONTENT, 'bool', true, 'Profilde üyenin kayıtları', 'Üyelik',
                'Herkese açık üye profilinde üyenin yayındaki kayıtları (ilan, gönderi…) türüne göre bölüm bölüm görünür. Başka araçların bölümleri kendi ayarlarında.'),
            new SettingDefinition(MemberProfile::PHONE_REQUIRED, 'bool', false, 'Telefon zorunlu', 'Üyelik',
                'Açıksa üye profilini telefon numarası yazmadan kaydedemez. Telefon herkese açık profilde yalnızca üye açarsa görünür.'),
            new SettingDefinition(MemberPhone::SIGNUP, 'bool', false, 'Telefonla üyelik', 'Üyelik',
                'Açıksa ziyaretçi telefon numarasıyla, SMS koduyla üye olur ve girer; e-posta isteğe bağlıdır (e-postası olmayan üye olabilir). SMS aracı açık ve sağlayıcı ayarlı olmalı; her kod bir SMS.'),
            new SettingDefinition(Organizations::SETTING, 'string', 'off', 'Kurumlar', 'Üyelik',
                'Üyeler kurumlara (oda, hastane, okul, ekip) sahip, yönetici ya da üye olarak bağlanır; araçlar kurumun yöneticisine ve üyesine Hesabım\'da ayrı sayfa verir. Kurumları panelde Gelenler › Kurumlar\'dan yönetirsiniz.',
                null, null, '', ['off' => 'Kapalı', 'admins' => 'Açık: kurumu yalnızca site yönetimi açar', 'members' => 'Açık: doğrulanmış üyeler de kurum açar']),
        ];
    }

    /**
     * Üyeler kişisel veri: indirilen yedeğe ve geri yüklemeye ayrıca seçilerek girer. Kurumlar ve üyelikleri de (kim
     * hangi kurumda). Oturumlar, anahtarlar ve davetler girmez.
     */
    public function backup(): array
    {
        return [new BackupPart('members', 'Site üyeleri', ['members', 'member_usernames', 'member_orgs', 'member_org_members'], personal: true, mediaLinks: ['members' => ['avatar_id']])];
    }

    public function widgets(): array
    {
        return [
            ['key' => 'members', 'label' => 'Üyeler', 'icon' => 'users', 'type' => 'stats', 'size' => 'sm', 'order' => 45, 'can' => self::VIEW,
                'link' => ['route' => 'members', 'label' => 'Tümü'],
                'data' => static fn () => ['items' => [
                    ['label' => 'Toplam üye', 'value' => DB::table('members')->count(), 'route' => 'members'],
                    ['label' => 'Son 7 günde', 'value' => DB::table('members')->where('created_at', '>=', now()->subDays(7)->format('Y-m-d H:i:s'))->count(), 'sub' => 'yeni üye'],
                ]]],
            ['key' => 'member-content', 'label' => 'Onay bekleyen üye kayıtları', 'icon' => 'clock', 'type' => 'list', 'size' => 'md', 'order' => 32, 'can' => self::VIEW,
                'description' => 'Üyelerin gönderdiği, panel onayı bekleyen kayıtlar (ilan, gönderi).',
                'data' => static fn () => self::pendingWidget()],
        ];
    }

    public function boot(): void
    {
        // Üye panelinin hazır sayfaları: Kayıtlarım yalnızca üyenin girebildiği tür varsa, Siparişlerim Mağaza açıkken,
        // Kurumlarım kurumlar açıkken.
        AccountPages::gate('content', static fn () => MemberContent::types() !== []);
        AccountPages::gate('orders', static fn () => Modules::enabled('commerce'));
        AccountPages::gate('orgs', static fn () => Organizations::enabled());
        if (app()->runningInConsole()) {
            self::commands();
        }
        // Profil şikâyet edilebilir (ad, kullanıcı adı, hakkında); karar "üyeyi kapat".
        MemberReports::subject('member', 'Profil', static function (int $id, int $reporter): ?array {
            $row = DB::table('members')->where('id', $id)->where('status', 'active')->first(['id', 'name', 'username', 'profile']);
            $about = $row ? (string) (json_decode((string) $row->profile, true)['about'] ?? '') : '';

            return $row ? ['excerpt' => trim(sprintf("%s (@%s)\n%s", $row->name, $row->username, $about)), 'target' => (int) $row->id] : null;
        });
        // Herkese açık profil sayfası (rota `member`): verisi ve <head>'i sunucuda.
        PageData::provide('member', static fn (string $locale, string $slug) => MemberProfile::page($slug, $locale));
        // Avatar Medya'da "kullanılıyor".
        MediaUsage::register('members', static fn (): iterable => DB::table('members')->whereNotNull('avatar_id')->pluck('avatar_id')->map('intval')->all(),
            static fn (int $id): array => DB::table('members')->where('avatar_id', $id)->limit(20)->get(['id', 'name'])
                ->map(static fn ($m) => ['source' => 'Üye avatarı', 'title' => (string) $m->name, 'url' => PanelUrl::to('members')])->all(),
            // Silinince profil baş harflere döner.
            static function (int $id): void {
                DB::table('members')->where('avatar_id', $id)->update(['avatar_id' => null]);
            });
        // Kayıt sahibi: adı (panel listesi ve formu); yedekte e-postasının (e-postasız üyede doğrulanmış telefonunun)
        // özetiyle taşınır, geri yüklemede ondan bulunur.
        Owners::register(
            'member',
            static fn (array $ids) => DB::table('members')->whereIn('id', $ids)->pluck('name', 'id')->mapWithKeys(static fn ($name, $id) => [(int) $id => (string) $name])->all(),
            static fn (int $id) => self::ownerKey(DB::table('members')->where('id', $id)->first(['email', 'phone', 'phone_verified_at'])),
            static function (array $keys) {
                $wanted = array_flip($keys);
                $found = [];
                foreach (DB::table('members')->select(['id', 'email', 'phone', 'phone_verified_at'])->orderBy('id')->cursor() as $row) {
                    $key = self::ownerKey($row);
                    if ($key !== null && isset($wanted[$key])) {
                        $found[$key] = (int) $row->id;
                    }
                }

                return $found;
            },
        );
        // Panel onayladı ya da reddetti: üyenin cihazlarına anlık bildirim.
        Event::listen(ContentReviewed::class, static function (ContentReviewed $reviewed) {
            if ($reviewed->record->ownerType === 'member') {
                self::tell((int) $reviewed->record->ownerId, $reviewed->type, $reviewed->record->data, $reviewed->approved ? 'approved' : 'rejected');
            }
        });
        // Süresi dolan üye kaydı: üyenin cihazlarına anlık bildirim.
        Event::listen(ContentExpired::class, static function (ContentExpired $expired) {
            $type = Types::forPostType($expired->postType);
            foreach ($expired->ids as $id) {
                $record = $type?->find($id);
                if ($type && $record?->ownerType === 'member') {
                    self::tell((int) $record->ownerId, $type, $record->data, 'expired');
                }
            }
        });
        // Sipariş durumu değişti: siparişin e-postası doğrulanmış bir üyeninse cihazlarına anlık bildirim.
        Event::listen(EventRecorded::class, static function (EventRecorded $recorded) {
            $event = $recorded->event;
            if ($event->type !== 'commerce.order_status' || ! DB::getSchemaBuilder()->hasTable('commerce_orders')) {
                return;
            }
            $order = DB::table('commerce_orders')->where('id', $event->subjectId)->first();
            $member = $order ? DB::table('members')->where('email', $order->customer_email)->whereNotNull('email_verified_at')->first() : null;
            if ($member) {
                $locale = (string) ($member->locale ?: 'tr');
                MemberNotifications::notify(
                    (int) $member->id,
                    'commerce.order',
                    CommerceText::get('status.'.$order->status, $locale).' · '.$order->number,
                    mb_substr((string) $order->customer_name, 0, 80),
                    parse_url(Members::pageUrl($locale), PHP_URL_PATH) ?: '/',
                );
            }
        });
    }

    /**
     * Üyenin kaydının durumu değişti (onay, ret, süre dolumu): üyenin anlık bildirim açık cihazlarına, "Kayıtlarım"a
     * bağlantıyla. Metin üyenin dilinde (site sözlüğü `account.push.<durum>`; yoksa Türkçe).
     */
    public static function tell(int $memberId, ContentType $type, array $data, string $event): void
    {
        $member = DB::table('members')->where('id', $memberId)->first();
        if (! $member) {
            return;
        }
        $locale = (string) ($member->locale ?: 'tr');
        $titles = ['approved' => 'Kaydınız yayında', 'rejected' => 'Kaydınız onaylanmadı', 'expired' => 'Kaydınızın süresi doldu'];
        $title = (string) ($data['i18n'][$locale]['title'] ?? '');
        foreach ((array) ($data['i18n'] ?? []) as $other) {
            $title = $title !== '' ? $title : (string) ($other['title'] ?? '');
        }
        // Hesabım'daki zil ve anlık bildirim (MemberNotifications).
        MemberNotifications::notify(
            $memberId,
            'content.'.$event,
            SiteManifest::string('member'.ucfirst($event), $locale, $titles[$event] ?? $titles['approved']),
            mb_substr(strip_tags($title), 0, 80),
            parse_url(Members::pageUrl($locale), PHP_URL_PATH) ?: '/',
        );
    }

    /** Genel bakış kartı: kişinin düzenleyebildiği türlerde onay bekleyen en eski kayıtlar. */
    private static function pendingWidget(): array
    {
        $types = [];
        foreach (MemberContent::types() as $type) {
            if (auth()->user()?->can($type->capability())) {
                $types[$type->postType()] = $type;
            }
        }
        if (! $types) {
            return ['note' => '', 'empty' => 'Onay bekleyen kayıt yok.', 'items' => []];
        }
        $query = DB::table('contents')->whereIn('type', array_keys($types))->where('status', 'pending')->whereNull('deleted_at');
        $total = (clone $query)->count();
        $rows = $query->orderBy('updated_at')->limit(6)->get(['id', 'type', 'title', 'owner_type', 'owner_id', 'updated_at']);
        $names = Owners::names($rows->filter(static fn ($r) => $r->owner_type !== null)->map(static fn ($r) => ['type' => (string) $r->owner_type, 'id' => (int) $r->owner_id])->values()->all());

        return [
            'note' => $total ? "{$total} kayıt onay bekliyor." : '',
            'empty' => 'Onay bekleyen kayıt yok.',
            'items' => $rows->map(static fn ($r) => [
                'title' => (string) $r->title, 'meta' => trim($types[$r->type]->labels()[1].' · '.($names[$r->owner_type.':'.$r->owner_id] ?? ''), ' ·'),
                'time' => Clock::local((string) $r->updated_at), 'badge' => ['Onay bekliyor', 'warning'],
                'route' => 'editor', 'params' => ['type' => $types[$r->type]->name(), 'id' => (int) $r->id],
            ])->all(),
        ];
    }

    /**
     * Panel yalnızca yönetimin: sıradan kişilerin panel hesaplarını site üyesine taşır (UsersToMembers).
     *
     *   php artisan kodmob:users-to-members --role=ogretmen [--org=3 --org-role=member] [--passive] [--dry-run]
     */
    private static function commands(): void
    {
        Artisan::command('kodmob:users-to-members {--role=* : taşınacak panel rolü (birden çok olabilir; admin taşınmaz)} {--org= : üyelerin ekleneceği kurumun kimliği} {--org-role=member : kurumdaki rolü (owner, manager, member)} {--passive : taşınan panel hesabını pasife al} {--dry-run : yazmadan dene}', function () {
            /** @var Command $this */
            $roles = array_values(array_filter((array) $this->option('role')));
            if ($roles === []) {
                $this->error('En az bir rol yazın: --role=<rol>');

                return 1;
            }
            $org = $this->option('org') !== null ? (int) $this->option('org') : null;
            $result = UsersToMembers::run($roles, $org, (string) $this->option('org-role'), (bool) $this->option('passive'), (bool) $this->option('dry-run'));
            $this->info(($this->option('dry-run') ? 'Deneme (hiçbir şey yazılmadı)' : 'Taşındı').": {$result['created']} yeni üye, {$result['existing']} var olan üye, {$result['joined']} kuruma eklendi, {$result['passive']} panel hesabı pasife alındı.");
            foreach ($result['people'] as $line) {
                $this->line('  '.$line);
            }
            foreach ($result['skipped'] as $line) {
                $this->warn('  atlandı: '.$line);
            }

            return 0;
        })->purpose('Panel hesabı açılmış sıradan kişileri site üyesine taşır (panel yalnızca yönetimin)');
    }

    /** Yedekte kayıt sahibinin anahtarı: e-postanın özeti, e-postasız üyede doğrulanmış telefonun (yoksa null). */
    private static function ownerKey(?object $row): ?string
    {
        if ($row === null) {
            return null;
        }
        if ((string) ($row->email ?? '') !== '') {
            return hash('sha256', (string) $row->email);
        }

        return (string) ($row->phone ?? '') !== '' && ($row->phone_verified_at ?? null) !== null ? hash('sha256', 'phone:'.$row->phone) : null;
    }

    public function schedule(Schedule $schedule): void
    {
        $schedule->call(static function () {
            DB::table('member_sessions')->where('expires_at', '<', Clock::now())->delete();
            DB::table('member_tokens')->where('expires_at', '<', Clock::now())->delete();
            // Doğrulanmamış, hiç giriş yapılmamış ve 30 günü geçen kayıtlar (yanlış ya da başkasının adresi). Telefonu
            // doğrulanmış üye (telefonla üyelik, paketin açtığı üye) e-postasız da kalır.
            DB::table('members')->whereNull('email_verified_at')->whereNull('google_id')->whereNull('phone_verified_at')->whereNull('last_login_at')
                ->where('created_at', '<', now()->subDays(30)->format('Y-m-d H:i:s'))->delete();
            MemberContent::orphans();
            MemberNotifications::prune();
        })->name('members:prune')->dailyAt('03:40');
    }
}
