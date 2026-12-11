<?php

namespace Kodmob\Orgs;

use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\MessageCatalog;
use App\Core\Http\Translatable;
use App\Core\Mail\SendMail;
use App\Core\Mail\SiteMail;
use App\Core\Modules;
use App\Core\Settings\SettingsService;
use App\Core\Sms\Sms;
use App\Core\Sms\SmsSettings;
use App\Core\Support\Clock;
use App\Core\Support\Phone;
use App\Core\Support\Text;
use App\Modules\Account\AppUrl;
use App\Modules\Auth\Models\User;
use App\Modules\Notifications\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kurumlar (6.0 aşama 3g2; Site üyeliği paketinin Kurumlar'ı kişiye taşındı): oda, hastane, okul, şirket ekibi. Kişi
 * (`users`) bir ya da birkaç kuruma rolüyle bağlanır:
 *
 * - `owner` (sahip): her şey; kurumu siler, rolleri değiştirir. Birden çok sahip olabilir, en az biri kalır.
 * - `manager` (yönetici): kişileri davet eder, `member` rolündekileri çıkarır, unvan yazar; modüllerin yönetim sayfaları.
 * - `member` (üye): modüllerin üye sayfaları.
 *
 * Kim kurum açar: ayar `orgs.mode` (`admins` yalnızca site yönetimi, `members` doğrulanmış e-postalı kişi de). Kurumları
 * kapatmak paketi kapatmaktır. Modül kurumun kaydını kendi tablosunda `org_id` ile tutar; kurum silinirken `onDelete()`
 * ile kaydettiği işlev çalışır. Modülün ucu kurumu ve rolü `context()` ile alır (istekteki `org`; rol sunucuda).
 *
 * Davet: e-posta adresine ya da (e-postası olmayan kişi için) telefona, 7 gün; anahtarın yalnızca özeti saklanır.
 * Kabul eden kişinin doğrulanmış e-postası ya da telefonu davetinkiyle aynı olmalı (bağlantı başkasına iletilse de
 * başkası kuruma giremez).
 */
final class Orgs
{
    public const SETTING = 'orgs.mode';

    public const MODES = ['admins', 'members'];

    public const OWNER = 'owner';

    public const MANAGER = 'manager';

    public const MEMBER = 'member';

    /** Rol → düzey (büyük olan küçüğün yapabildiğini yapar). */
    public const ROLES = [self::OWNER => 3, self::MANAGER => 2, self::MEMBER => 1];

    public const INVITE_DAYS = 7;

    /** Bir kurumda bekleyen en çok davet; bir kişinin açabileceği en çok kurum. */
    private const MAX_INVITES = 100;

    private const MAX_OWNED = 20;

    /** @var list<callable(int):void> kurum silinirken (modüllerin boot()'u) */
    private static array $deleting = [];

    /** Kancaların kaydedildiği açılış (Modules::bootId): eski açılışın kancası çalışmaz. */
    private static int $deletingBoot = -1;

    public static function mode(): string
    {
        return (string) SettingsService::instance()->get(self::SETTING) === 'members' ? 'members' : 'admins';
    }

    /** Kurum silinirken çalışacak işlev (modülün `org_id`'li kayıtları): `Orgs::onDelete(fn (int $orgId) => …)`. */
    public static function onDelete(callable $callback): void
    {
        if (self::$deletingBoot !== Modules::bootId()) {
            self::$deleting = [];
            self::$deletingBoot = Modules::bootId();
        }
        self::$deleting[] = $callback;
    }

    /** @return list<callable(int):void> bu açılışta kaydedilen kancalar */
    private static function deletingHooks(): array
    {
        return self::$deletingBoot === Modules::bootId() ? self::$deleting : [];
    }

    /** Rol, istenen düzeyde mi (yönetici için yönetici ya da sahip). */
    public static function atLeast(?string $role, string $required): bool
    {
        return $role !== null && (self::ROLES[$role] ?? 0) >= (self::ROLES[$required] ?? PHP_INT_MAX);
    }

    // ------------------------------------------------------------ okuma

    /** @return array{id:int,name:string,slug:string,status:string,created_at:string,members:int}|null */
    public static function find(int $id): ?array
    {
        $row = DB::table('orgs')->where('id', $id)->first();

        return $row ? self::row($row) : null;
    }

    /** Kişinin kurumları (açık olanlar), rolü ve unvanıyla; ada göre. @return list<array<string,mixed>> */
    public static function forUser(int $userId): array
    {
        return DB::table('org_members as m')->join('orgs as o', 'o.id', '=', 'm.org_id')
            ->where('m.user_id', $userId)->where('o.status', 'active')->orderBy('o.name')
            ->get(['o.id', 'o.name', 'o.slug', 'm.role', 'm.title'])
            ->map(static fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name, 'slug' => (string) $r->slug, 'role' => (string) $r->role, 'title' => (string) $r->title])
            ->all();
    }

    /** Kişinin açık kurumdaki rolü (üye değilse ya da kurum kapalıysa null). */
    public static function role(int $orgId, int $userId): ?string
    {
        $role = DB::table('org_members as m')->join('orgs as o', 'o.id', '=', 'm.org_id')
            ->where('m.org_id', $orgId)->where('m.user_id', $userId)->where('o.status', 'active')->value('m.role');

        return is_string($role) ? $role : null;
    }

    /** @return list<array{user_id:int,name:string,email:string,phone:string,username:string,role:string,title:string,created_at:string}> */
    public static function members(int $orgId): array
    {
        return DB::table('org_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.org_id', $orgId)->orderByRaw("CASE m.role WHEN 'owner' THEN 0 WHEN 'manager' THEN 1 ELSE 2 END")->orderBy('u.display_name')
            ->get(['m.user_id', 'u.display_name', 'u.email', 'u.phone', 'u.username', 'm.role', 'm.title', 'm.created_at'])
            ->map(static fn ($r) => [
                'user_id' => (int) $r->user_id, 'name' => (string) $r->display_name, 'email' => (string) ($r->email ?? ''), 'phone' => (string) ($r->phone ?? ''),
                'username' => (string) ($r->username ?? ''), 'role' => (string) $r->role, 'title' => (string) $r->title, 'created_at' => Clock::local((string) $r->created_at),
            ])->all();
    }

    /**
     * Kurumun bekleyen davetleri; `contact`: e-posta ya da (telefonla davette) telefon.
     *
     * @return list<array{id:int,email:string,phone:string,contact:string,role:string,title:string,expires_at:string}>
     */
    public static function invites(int $orgId): array
    {
        return DB::table('org_invites')->where('org_id', $orgId)->where('expires_at', '>', Clock::now())->orderByDesc('id')
            ->get(['id', 'email', 'phone', 'role', 'title', 'expires_at'])
            ->map(static fn ($r) => [
                'id' => (int) $r->id, 'email' => (string) $r->email, 'phone' => (string) $r->phone, 'contact' => (string) ($r->email ?: $r->phone),
                'role' => (string) $r->role, 'title' => (string) $r->title, 'expires_at' => Clock::local((string) $r->expires_at),
            ])
            ->all();
    }

    /**
     * Kişinin doğrulanmış e-postasına ya da doğrulanmış telefonuna gelmiş, süresi dolmamış davetler (Kurumlarım).
     *
     * @return list<array{id:int,org_id:int,org:string,role:string}>
     */
    public static function invitesFor(User $user): array
    {
        [$email, $phone] = self::verifiedContacts($user);
        if ($email === null && $phone === null) {
            return [];
        }

        return DB::table('org_invites as i')->join('orgs as o', 'o.id', '=', 'i.org_id')
            ->where(static fn ($q) => $q->when($email !== null, static fn ($w) => $w->orWhere('i.email', $email))->when($phone !== null, static fn ($w) => $w->orWhere('i.phone', $phone)))
            ->where('i.expires_at', '>', Clock::now())->where('o.status', 'active')
            ->whereNotExists(static fn ($q) => $q->from('org_members as m')->whereColumn('m.org_id', 'i.org_id')->where('m.user_id', (int) $user->id))
            ->orderByDesc('i.id')->get(['i.id', 'i.org_id', 'o.name', 'i.role'])
            ->map(static fn ($r) => ['id' => (int) $r->id, 'org_id' => (int) $r->org_id, 'org' => (string) $r->name, 'role' => (string) $r->role])
            ->all();
    }

    /**
     * Modülün ucu için kurum ve rol: istekteki `org` (sorgu, gövde ya da `X-Km-Org` başlığı). Kişi o kurumda değilse ya
     * da rolü yetmiyorsa 403.
     *
     * @return array{id:int,name:string,slug:string,role:string}
     */
    public static function context(Request $request, User $user, string $minRole = self::MEMBER): array
    {
        $id = (int) ($request->input('org') ?: $request->header('X-Km-Org', '0'));
        $role = $id > 0 ? self::role($id, (int) $user->id) : null;
        if (! self::atLeast($role, $minRole)) {
            throw new DomainException('km_org_forbidden', 'Bu kurumda bu işlem için yetkiniz yok.', 403);
        }
        $org = (array) self::find($id);

        return ['id' => $id, 'name' => (string) $org['name'], 'slug' => (string) $org['slug'], 'role' => (string) $role];
    }

    // ------------------------------------------------------------ kurum

    /** Kurum açar; `$ownerId` verilirse sahibi o kişidir (yönetimden açılan kurumun sahibi sonradan davet edilebilir). */
    public static function create(string $name, ?int $ownerId = null): array
    {
        $name = self::name($name);
        $now = Clock::now();
        $id = (int) DB::table('orgs')->insertGetId(['name' => $name, 'slug' => self::slug($name), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        if ($ownerId !== null) {
            DB::table('org_members')->insert(['org_id' => $id, 'user_id' => $ownerId, 'role' => self::OWNER, 'title' => '', 'created_at' => $now]);
        }

        return (array) self::find($id);
    }

    /** Kişinin kendi açtığı kurum (`orgs.mode` = members; doğrulanmış e-posta). */
    public static function createByUser(User $user, string $name): array
    {
        if (self::mode() !== 'members') {
            throw new DomainException('km_org_create_off', 'Bu sitede kurumu yalnızca site yönetimi açar.', 403);
        }
        if ($user->email_verified_at === null) {
            throw new DomainException('km_org_verify', 'Kurum açmak için önce e-posta adresinizi doğrulayın.', 403);
        }
        if (DB::table('org_members')->where('user_id', $user->id)->where('role', self::OWNER)->count() >= self::MAX_OWNED) {
            throw new DomainException('km_org_limit', MessageCatalog::format('En çok {count} kurum açabilirsiniz.', ['count' => self::MAX_OWNED]), 422);
        }

        return self::create($name, (int) $user->id);
    }

    /** Ad ve durum (`active` | `closed`; durum yalnızca yönetimden). */
    public static function update(int $orgId, array $input, bool $manage = false): array
    {
        $org = self::find($orgId) ?? throw new DomainException('km_org_missing', 'Kurum bulunamadı.', 404);
        $row = [];
        if (array_key_exists('name', $input)) {
            $row['name'] = self::name((string) $input['name']);
        }
        if ($manage && array_key_exists('status', $input)) {
            if (! in_array($input['status'], ['active', 'closed'], true)) {
                throw ValidationException::field('status', 'Durum açık ya da kapalı olmalı.');
            }
            $row['status'] = $input['status'];
        }
        if ($row) {
            DB::table('orgs')->where('id', $org['id'])->update($row + ['updated_at' => Clock::now()]);
        }

        return (array) self::find($orgId);
    }

    /** Kurumu ve üyeliklerini siler; modüllerin kayıtları onDelete işlevleriyle. */
    public static function delete(int $orgId): void
    {
        if (! DB::table('orgs')->where('id', $orgId)->exists()) {
            throw new DomainException('km_org_missing', 'Kurum bulunamadı.', 404);
        }
        DB::transaction(static function () use ($orgId) {
            foreach (self::deletingHooks() as $callback) {
                $callback($orgId);
            }
            DB::table('org_invites')->where('org_id', $orgId)->delete();
            DB::table('org_members')->where('org_id', $orgId)->delete();
            DB::table('orgs')->where('id', $orgId)->delete();
        });
    }

    // ------------------------------------------------------------ üyelik

    /**
     * Davet: e-postaya bağlantı ya da (e-postası olmayan kişi için) telefona SMS; kişi sitede varsa app'te bildirim de.
     * Sahip daveti yoktur (sahiplik kurumun içinde verilir). Aynı adrese / numaraya bekleyen davet yenilenir. Telefonla
     * davet kişi o numarayı doğrulamış olarak girince Kurumlarım'da görünür; SMS gönderilemezse davet yine durur.
     *
     * @param  string  $contact  e-posta ya da ülke kodlu telefon
     */
    public static function invite(int $orgId, string $contact, string $role, string $title = '', ?int $by = null, string $locale = ''): void
    {
        $org = self::find($orgId) ?? throw new DomainException('km_org_missing', 'Kurum bulunamadı.', 404);
        $contact = trim($contact);
        $email = Text::isEmail($contact) ? mb_strtolower($contact) : null;
        $phone = $email === null ? Phone::e164($contact) : null;
        if ($email === null && $phone === null) {
            throw ValidationException::field('email', 'Geçerli bir e-posta adresi ya da ülke kodlu telefon yazın.');
        }
        if (! in_array($role, [self::MANAGER, self::MEMBER], true)) {
            throw ValidationException::field('role', 'Rol yönetici ya da üye olmalı.');
        }
        $existing = $email !== null
            ? User::query()->whereRaw('LOWER(email) = ?', [$email])->first()
            : User::query()->where('phone', $phone)->whereNotNull('phone_verified_at')->first();
        if ($existing && DB::table('org_members')->where('org_id', $orgId)->where('user_id', $existing->id)->exists()) {
            throw ValidationException::field('email', 'Bu kişi zaten kurumun üyesi.');
        }
        DB::table('org_invites')->where('org_id', $orgId)->where($email !== null ? 'email' : 'phone', $email ?? $phone)->delete();
        if (DB::table('org_invites')->where('org_id', $orgId)->where('expires_at', '>', Clock::now())->count() >= self::MAX_INVITES) {
            throw new DomainException('km_org_invites', 'Bekleyen davet çok; önce eskilerini kaldırın.', 422);
        }
        $token = bin2hex(random_bytes(24));
        DB::table('org_invites')->insert([
            'org_id' => $orgId, 'email' => $email, 'phone' => $phone, 'role' => $role, 'title' => mb_substr(Text::field($title), 0, 80),
            'token_hash' => hash('sha256', $token), 'invited_by' => $by, 'created_at' => Clock::now(), 'expires_at' => Clock::later('+'.self::INVITE_DAYS.' days'),
        ]);
        $locale = $existing && (string) $existing->locale !== '' ? (string) $existing->locale : $locale;
        $en = $locale === 'en';
        $url = AppUrl::absolute('orgs', $locale ?: null, ['davet' => $token]);
        if ($email === null) {
            self::inviteSms((string) $phone, $org['name'], $url, $en);
        } else {
            SendMail::to($email, new SiteMail(
                $en ? 'Invitation: '.$org['name'] : 'Davet: '.$org['name'],
                $en ? ['Hello,', "You have been invited to join {$org['name']}. Sign in or create an account with this email address to accept. The link is valid for ".self::INVITE_DAYS.' days.']
                    : ['Merhaba,', "{$org['name']} sizi aralarına davet etti. Kabul etmek için bu e-posta adresiyle giriş yapın ya da hesap açın. Bağlantı ".self::INVITE_DAYS.' gün geçerlidir.'],
                [],
                ['label' => $en ? 'View invitation' : 'Daveti gör', 'url' => $url],
                mailLocale: $locale ?: null,
            ), 'orgs.invite');
        }
        if ($existing) {
            (new NotificationService)->create((int) $existing->id, 'orgs.invite', Translatable::of('Davet: {org}', ['org' => $org['name']]), '', AppUrl::to('orgs', $locale ?: null));
        }
    }

    /** Telefonla davetin SMS'i (SMS ayarlı değilse ya da gönderim düşerse davet yine durur: kişi girince görür). */
    private static function inviteSms(string $phone, string $org, string $url, bool $en): void
    {
        if (! Modules::enabled('sms') || ! SmsSettings::enabled()) {
            return;
        }
        $text = $en
            ? sprintf('%s invited you to join. Sign in with this phone number to accept: %s', $org, $url)
            : sprintf('%s sizi davet etti. Kabul etmek için bu numarayla giriş yapın: %s', $org, $url);
        try {
            Sms::send([['to' => $phone, 'name' => '']], $text, 'orgs.invite');
        } catch (Throwable $e) {
            Log::warning('Kurum daveti SMS ile gönderilemedi: '.$e->getMessage());
        }
    }

    /** Bağlantıdaki anahtarla kabul (kişinin doğrulanmış e-postası ya da telefonu davetinkiyle aynı olmalı). */
    public static function accept(string $token, User $user): array
    {
        $invite = DB::table('org_invites')->where('token_hash', hash('sha256', $token))->where('expires_at', '>', Clock::now())->first();
        if (! $invite) {
            throw ValidationException::field('token', 'Davet geçersiz ya da süresi dolmuş.');
        }

        return self::join($invite, $user);
    }

    /** Kurumlarım'daki davetten kabul (davet kişinin doğrulanmış e-postasına ya da telefonuna gelmiş olmalı). */
    public static function acceptInvite(int $inviteId, User $user): array
    {
        $invite = DB::table('org_invites')->where('id', $inviteId)->where('expires_at', '>', Clock::now())->first();
        if (! $invite) {
            throw new DomainException('km_org_invite_missing', 'Davet bulunamadı ya da süresi dolmuş.', 404);
        }

        return self::join($invite, $user);
    }

    /** Kişiye gelen daveti reddeder (yalnızca kendi e-postasına ya da telefonuna geleni). */
    public static function declineInvite(int $inviteId, User $user): void
    {
        if (in_array($inviteId, array_column(self::invitesFor($user), 'id'), true)) {
            DB::table('org_invites')->where('id', $inviteId)->delete();
        }
    }

    public static function cancelInvite(int $orgId, int $inviteId): void
    {
        DB::table('org_invites')->where('org_id', $orgId)->where('id', $inviteId)->delete();
    }

    /**
     * Rol ve unvan. `$actor`: işlemi yapanın rolü (null: site yönetimi). Yönetici yalnızca `member` rolündekinin
     * unvanını değiştirir; rolü sahip değiştirir. En az bir sahip kalır.
     */
    public static function setRole(int $orgId, int $userId, ?string $role, ?string $title, ?string $actor = null): void
    {
        $current = DB::table('org_members')->where('org_id', $orgId)->where('user_id', $userId)->value('role');
        if (! is_string($current)) {
            throw new DomainException('km_org_not_member', 'Bu kişi kurumun üyesi değil.', 404);
        }
        $row = [];
        if ($role !== null && $role !== $current) {
            if (! isset(self::ROLES[$role])) {
                throw ValidationException::field('role', 'Rol sahip, yönetici ya da üye olmalı.');
            }
            if ($actor !== null && $actor !== self::OWNER) {
                throw new DomainException('km_org_forbidden', 'Rolü yalnızca kurumun sahibi değiştirir.', 403);
            }
            if ($current === self::OWNER) {
                self::keepOwner($orgId, $userId);
            }
            $row['role'] = $role;
        }
        if ($title !== null) {
            if ($actor === self::MANAGER && $current !== self::MEMBER) {
                throw new DomainException('km_org_forbidden', 'Yönetici yalnızca üyelerin unvanını değiştirir.', 403);
            }
            $row['title'] = mb_substr(Text::field($title), 0, 80);
        }
        if ($row) {
            DB::table('org_members')->where('org_id', $orgId)->where('user_id', $userId)->update($row);
        }
    }

    /** Kurumdan çıkarır. Yönetici yalnızca `member` rolündekini çıkarır; son sahip çıkarılamaz. */
    public static function remove(int $orgId, int $userId, ?string $actor = null): void
    {
        $current = DB::table('org_members')->where('org_id', $orgId)->where('user_id', $userId)->value('role');
        if (! is_string($current)) {
            throw new DomainException('km_org_not_member', 'Bu kişi kurumun üyesi değil.', 404);
        }
        if ($actor !== null && $actor !== self::OWNER && $current !== self::MEMBER) {
            throw new DomainException('km_org_forbidden', 'Yönetici yalnızca üyeleri çıkarabilir.', 403);
        }
        if ($current === self::OWNER) {
            self::keepOwner($orgId, $userId);
        }
        DB::table('org_members')->where('org_id', $orgId)->where('user_id', $userId)->delete();
    }

    /** Kişinin kurumdan ayrılması (son sahip, başka kişi varsa önce sahipliği verir; tek kişiyse kurum silinir). */
    public static function leave(int $orgId, User $user): void
    {
        $role = DB::table('org_members')->where('org_id', $orgId)->where('user_id', $user->id)->value('role');
        if (! is_string($role)) {
            return;
        }
        $others = DB::table('org_members')->where('org_id', $orgId)->where('user_id', '!=', $user->id)->count();
        if ($others === 0) {
            self::delete($orgId);

            return;
        }
        self::remove($orgId, (int) $user->id);
    }

    /**
     * Hesabı silinen kişi (Üyelik'in hesap silmesi; ErasesPersonalData): sahibi olduğu kurumda başka sahip yoksa sahiplik
     * en eski yöneticiye, yoksa en eski üyeye geçer; kimse kalmazsa kurum silinir. Üyelikleri gider, gönderdiği davetler
     * kişiden ayrılır.
     */
    public static function erase(int $userId): void
    {
        $owned = DB::table('org_members')->where('user_id', $userId)->where('role', self::OWNER)->pluck('org_id')->map('intval')->all();
        foreach ($owned as $orgId) {
            if (DB::table('org_members')->where('org_id', $orgId)->where('role', self::OWNER)->where('user_id', '!=', $userId)->exists()) {
                continue;
            }
            $heir = DB::table('org_members')->where('org_id', $orgId)->where('user_id', '!=', $userId)
                ->orderByRaw("CASE role WHEN 'manager' THEN 0 ELSE 1 END")->orderBy('id')->value('user_id');
            if ($heir === null) {
                self::delete($orgId);
            } else {
                DB::table('org_members')->where('org_id', $orgId)->where('user_id', $heir)->update(['role' => self::OWNER]);
            }
        }
        DB::table('org_members')->where('user_id', $userId)->delete();
        DB::table('org_invites')->where('invited_by', $userId)->update(['invited_by' => null]);
    }

    // ------------------------------------------------------------ yardımcılar

    /** @return array{0:?string,1:?string} kişinin doğrulanmış e-postası ve telefonu */
    private static function verifiedContacts(User $user): array
    {
        $email = $user->email_verified_at !== null && (string) $user->email !== '' ? mb_strtolower((string) $user->email) : null;
        $phone = $user->phone_verified_at !== null && (string) $user->phone !== '' ? (string) $user->phone : null;

        return [$email, $phone];
    }

    /** Davet kabulü: e-posta ya da telefon eşleşmesi, üyelik, davetin silinmesi. */
    private static function join(object $invite, User $user): array
    {
        [$email, $phone] = self::verifiedContacts($user);
        if ((string) ($invite->phone ?? '') !== '') {
            // Telefonla davet: kişinin doğrulanmış telefonu davetinkiyle aynı olmalı.
            if ($phone === null) {
                throw new DomainException('km_org_verify_phone', 'Daveti kabul etmek için önce telefonunuzu doğrulayın.', 403);
            }
            if ($phone !== (string) $invite->phone) {
                throw new DomainException('km_org_invite_phone', 'Bu davet başka bir telefon numarasına gönderildi.', 403);
            }
        } else {
            if ($email === null) {
                throw new DomainException('km_org_verify', 'Daveti kabul etmek için önce e-posta adresinizi doğrulayın.', 403);
            }
            if ($email !== (string) $invite->email) {
                throw new DomainException('km_org_invite_email', 'Bu davet başka bir e-posta adresine gönderildi.', 403);
            }
        }
        $org = self::find((int) $invite->org_id);
        if ($org === null || $org['status'] !== 'active') {
            throw new DomainException('km_org_invite_missing', 'Davet bulunamadı ya da süresi dolmuş.', 404);
        }
        if (! DB::table('org_members')->where('org_id', $invite->org_id)->where('user_id', $user->id)->exists()) {
            DB::table('org_members')->insert([
                'org_id' => $invite->org_id, 'user_id' => $user->id, 'role' => (string) $invite->role, 'title' => (string) $invite->title, 'created_at' => Clock::now(),
            ]);
        }
        DB::table('org_invites')->where('id', $invite->id)->delete();

        return $org;
    }

    private static function keepOwner(int $orgId, int $userId): void
    {
        if (! DB::table('org_members')->where('org_id', $orgId)->where('role', self::OWNER)->where('user_id', '!=', $userId)->exists()) {
            throw new DomainException('km_org_last_owner', 'Kurumun en az bir sahibi kalmalı; önce başka birine sahiplik verin.', 422);
        }
    }

    private static function name(string $name): string
    {
        $name = mb_substr(Text::field($name), 0, 120);
        if (mb_strlen($name) < 2) {
            throw ValidationException::field('name', 'Kurumun adı en az 2 karakter olmalı.');
        }

        return $name;
    }

    /** Benzersiz kısa ad (adresler ve dışa aktarım için): ad + gerekirse -2, -3… */
    public static function slug(string $name): string
    {
        $base = mb_substr(Text::slug($name), 0, 70) ?: 'kurum';
        $slug = $base;
        for ($i = 2; DB::table('orgs')->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    private static function row(object $row): array
    {
        return [
            'id' => (int) $row->id, 'name' => (string) $row->name, 'slug' => (string) $row->slug, 'status' => (string) $row->status,
            'created_at' => Clock::local((string) $row->created_at),
            'members' => DB::table('org_members')->where('org_id', $row->id)->count(),
        ];
    }
}
