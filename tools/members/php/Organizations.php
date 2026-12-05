<?php

namespace Kodmob\Members;

use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Mail\SendMail;
use App\Core\Mail\SiteMail;
use App\Core\Modules;
use App\Core\Settings\SettingsService;
use App\Core\Sms\Sms;
use App\Core\Support\Clock;
use App\Core\Support\Text;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kurumlar (docs/uye-paneli-raporu.md): oda, hastane, okul, şirket ekibi. Üye bir ya da birkaç kuruma rolüyle bağlanır:
 *
 * - `owner` (sahip): her şey; kurumu siler, rolleri değiştirir. Birden çok sahip olabilir, en az biri kalır.
 * - `manager` (yönetici): üyeleri davet eder, `member` rolündekileri çıkarır, unvan yazar; modüllerin yönetim sayfaları.
 * - `member` (üye): modüllerin üye sayfaları.
 *
 * Kim kurum açar: ayar `members.orgs` (`off` kapalı, `admins` yalnızca panelden, `members` doğrulanmış üye de açar).
 * Modül kurumun kaydını kendi tablosunda `org_id` ile tutar; kurum silinirken `onDelete()` ile kaydettiği işlev çalışır.
 * Modülün üye ucu kurumu ve rolü `context()` ile alır (istekteki `org`; rol sunucuda denetlenir).
 *
 * Davet: e-posta adresine, 7 gün; anahtarın yalnızca özeti saklanır. Kabul eden üyenin e-postası doğrulanmış ve
 * davetinkiyle aynı olmalı (bağlantı başkasına iletilse de başkası kuruma giremez).
 */
final class Organizations
{
    public const SETTING = 'members.orgs';

    public const OWNER = 'owner';

    public const MANAGER = 'manager';

    public const MEMBER = 'member';

    /** Rol → düzey (büyük olan küçüğün yapabildiğini yapar). */
    public const ROLES = [self::OWNER => 3, self::MANAGER => 2, self::MEMBER => 1];

    public const INVITE_DAYS = 7;

    /** Bir kurumda bekleyen en çok davet; bir üyenin açabileceği en çok kurum. */
    private const MAX_INVITES = 100;

    private const MAX_OWNED = 20;

    /** @var list<callable(int):void> kurum silinirken (modüllerin boot()'u) */
    private static array $deleting = [];

    /** Kancaların kaydedildiği açılış (Modules::bootId): eski açılışın kancası çalışmaz. */
    private static int $deletingBoot = -1;

    public static function mode(): string
    {
        $mode = (string) SettingsService::instance()->get(self::SETTING);

        return in_array($mode, ['admins', 'members'], true) ? $mode : 'off';
    }

    public static function enabled(): bool
    {
        return self::mode() !== 'off';
    }

    /** Kurum silinirken çalışacak işlev (modülün `org_id`'li kayıtları): `Organizations::onDelete(fn (int $orgId) => …)`. */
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

    /** Rol, istenen düzeyde mi (`org.manager` için yönetici ya da sahip). */
    public static function atLeast(?string $role, string $required): bool
    {
        return $role !== null && (self::ROLES[$role] ?? 0) >= (self::ROLES[$required] ?? PHP_INT_MAX);
    }

    // ------------------------------------------------------------ okuma

    /** @return array{id:int,name:string,slug:string,status:string,created_at:string,members:int}|null */
    public static function find(int $id): ?array
    {
        $row = DB::table('member_orgs')->where('id', $id)->first();

        return $row ? self::row($row) : null;
    }

    /** Üyenin kurumları (açık olanlar), rolü ve unvanıyla; ada göre. @return list<array<string,mixed>> */
    public static function forMember(int $memberId): array
    {
        return DB::table('member_org_members as m')->join('member_orgs as o', 'o.id', '=', 'm.org_id')
            ->where('m.member_id', $memberId)->where('o.status', 'active')->orderBy('o.name')
            ->get(['o.id', 'o.name', 'o.slug', 'm.role', 'm.title'])
            ->map(static fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name, 'slug' => (string) $r->slug, 'role' => (string) $r->role, 'title' => (string) $r->title])
            ->all();
    }

    /** Üyenin açık kurumdaki rolü (üye değilse ya da kurum kapalıysa null). */
    public static function role(int $orgId, int $memberId): ?string
    {
        $role = DB::table('member_org_members as m')->join('member_orgs as o', 'o.id', '=', 'm.org_id')
            ->where('m.org_id', $orgId)->where('m.member_id', $memberId)->where('o.status', 'active')->value('m.role');

        return is_string($role) ? $role : null;
    }

    /** @return list<array{member_id:int,name:string,email:string,phone:string,username:string,role:string,title:string,created_at:string}> */
    public static function members(int $orgId): array
    {
        return DB::table('member_org_members as m')->join('members as u', 'u.id', '=', 'm.member_id')
            ->where('m.org_id', $orgId)->orderByRaw("CASE m.role WHEN 'owner' THEN 0 WHEN 'manager' THEN 1 ELSE 2 END")->orderBy('u.name')
            ->get(['m.member_id', 'u.name', 'u.email', 'u.phone', 'u.username', 'm.role', 'm.title', 'm.created_at'])
            ->map(static fn ($r) => [
                'member_id' => (int) $r->member_id, 'name' => (string) $r->name, 'email' => (string) $r->email, 'phone' => (string) ($r->phone ?? ''), 'username' => (string) ($r->username ?? ''),
                'role' => (string) $r->role, 'title' => (string) $r->title, 'created_at' => Clock::local((string) $r->created_at),
            ])->all();
    }

    /**
     * Kurumun bekleyen davetleri; `contact`: e-posta ya da (telefonla davette) telefon.
     *
     * @return list<array{id:int,email:string,phone:string,contact:string,role:string,title:string,expires_at:string}>
     */
    public static function invites(int $orgId): array
    {
        return DB::table('member_org_invites')->where('org_id', $orgId)->where('expires_at', '>', Clock::now())->orderByDesc('id')
            ->get(['id', 'email', 'phone', 'role', 'title', 'expires_at'])
            ->map(static fn ($r) => [
                'id' => (int) $r->id, 'email' => (string) $r->email, 'phone' => (string) $r->phone, 'contact' => (string) ($r->email ?: $r->phone),
                'role' => (string) $r->role, 'title' => (string) $r->title, 'expires_at' => Clock::local((string) $r->expires_at),
            ])
            ->all();
    }

    /**
     * Üyenin doğrulanmış e-postasına ya da doğrulanmış telefonuna gelmiş, süresi dolmamış davetler (Kurumlarım).
     *
     * @return list<array{id:int,org_id:int,org:string,role:string}>
     */
    public static function invitesFor(array $member): array
    {
        $email = ! empty($member['verified']) && (string) $member['email'] !== '' ? mb_strtolower((string) $member['email']) : null;
        $phone = ! empty($member['phone_verified']) && (string) ($member['phone'] ?? '') !== '' ? (string) $member['phone'] : null;
        if ($email === null && $phone === null) {
            return [];
        }

        return DB::table('member_org_invites as i')->join('member_orgs as o', 'o.id', '=', 'i.org_id')
            ->where(static fn ($q) => $q->when($email !== null, static fn ($w) => $w->orWhere('i.email', $email))->when($phone !== null, static fn ($w) => $w->orWhere('i.phone', $phone)))
            ->where('i.expires_at', '>', Clock::now())->where('o.status', 'active')
            ->whereNotExists(static fn ($q) => $q->from('member_org_members as m')->whereColumn('m.org_id', 'i.org_id')->where('m.member_id', (int) $member['id']))
            ->orderByDesc('i.id')->get(['i.id', 'i.org_id', 'o.name', 'i.role'])
            ->map(static fn ($r) => ['id' => (int) $r->id, 'org_id' => (int) $r->org_id, 'org' => (string) $r->name, 'role' => (string) $r->role])
            ->all();
    }

    /**
     * Modülün üye ucu için kurum ve rol: istekteki `org` (sorgu, gövde ya da `X-Km-Org` başlığı). Üye o kurumda değilse
     * ya da rolü yetmiyorsa 403; kurum bu sitede kapalıysa (`members.orgs` = off) 404.
     *
     * @return array{id:int,name:string,slug:string,role:string}
     */
    public static function context(Request $request, array $member, string $minRole = self::MEMBER): array
    {
        if (! self::enabled()) {
            throw new DomainException('km_org_off', 'Bu sitede kurumlar kapalı.', 404);
        }
        $id = (int) ($request->input('org') ?: $request->header('X-Km-Org', '0'));
        $role = $id > 0 ? self::role($id, (int) $member['id']) : null;
        if (! self::atLeast($role, $minRole)) {
            throw new DomainException('km_org_forbidden', 'Bu kurumda bu işlem için yetkiniz yok.', 403);
        }
        $org = (array) self::find($id);

        return ['id' => $id, 'name' => (string) $org['name'], 'slug' => (string) $org['slug'], 'role' => (string) $role];
    }

    // ------------------------------------------------------------ kurum

    /** Kurum açar; `$ownerId` verilirse sahibi o üyedir (panelden açılan kurumun sahibi sonradan davet edilebilir). */
    public static function create(string $name, ?int $ownerId = null): array
    {
        $name = self::name($name);
        $now = Clock::now();
        $id = (int) DB::table('member_orgs')->insertGetId(['name' => $name, 'slug' => self::slug($name), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        if ($ownerId !== null) {
            DB::table('member_org_members')->insert(['org_id' => $id, 'member_id' => $ownerId, 'role' => self::OWNER, 'title' => '', 'created_at' => $now]);
        }

        return (array) self::find($id);
    }

    /** Üyenin kendi açtığı kurum (`members.orgs` = members; doğrulanmış e-posta). */
    public static function createByMember(array $member, string $name): array
    {
        if (self::mode() !== 'members') {
            throw new DomainException('km_org_create_off', 'Bu sitede kurumu yalnızca site yönetimi açar.', 403);
        }
        if (empty($member['verified'])) {
            throw new DomainException('km_org_verify', 'Kurum açmak için önce e-posta adresinizi doğrulayın.', 403);
        }
        if (DB::table('member_org_members')->where('member_id', $member['id'])->where('role', self::OWNER)->count() >= self::MAX_OWNED) {
            throw new DomainException('km_org_limit', 'En çok '.self::MAX_OWNED.' kurum açabilirsiniz.', 422);
        }

        return self::create($name, (int) $member['id']);
    }

    /** Ad ve durum (`active` | `closed`; durum yalnızca panelden). */
    public static function update(int $orgId, array $input, bool $panel = false): array
    {
        $org = self::find($orgId) ?? throw new DomainException('km_org_missing', 'Kurum bulunamadı.', 404);
        $row = [];
        if (array_key_exists('name', $input)) {
            $row['name'] = self::name((string) $input['name']);
        }
        if ($panel && array_key_exists('status', $input)) {
            if (! in_array($input['status'], ['active', 'closed'], true)) {
                throw ValidationException::field('status', 'Durum açık ya da kapalı olmalı.');
            }
            $row['status'] = $input['status'];
        }
        if ($row) {
            DB::table('member_orgs')->where('id', $org['id'])->update($row + ['updated_at' => Clock::now()]);
        }

        return (array) self::find($orgId);
    }

    /** Kurumu ve üyeliklerini siler; modüllerin kayıtları onDelete işlevleriyle. */
    public static function delete(int $orgId): void
    {
        if (! DB::table('member_orgs')->where('id', $orgId)->exists()) {
            throw new DomainException('km_org_missing', 'Kurum bulunamadı.', 404);
        }
        DB::transaction(static function () use ($orgId) {
            foreach (self::deletingHooks() as $callback) {
                $callback($orgId);
            }
            DB::table('member_org_invites')->where('org_id', $orgId)->delete();
            DB::table('member_org_members')->where('org_id', $orgId)->delete();
            DB::table('member_orgs')->where('id', $orgId)->delete();
        });
    }

    // ------------------------------------------------------------ üyelik

    /**
     * Davet: e-postaya bağlantı ya da (e-postası olmayan kişi için) telefona SMS; kişi sitede üyeyse bildirim de. Sahip
     * daveti yoktur (sahiplik kurumun içinde verilir). Aynı adrese / numaraya bekleyen davet yenilenir. Telefonla davet
     * kişi o numarayı doğrulamış olarak girince Kurumlarım'da görünür; SMS gönderilemezse davet yine durur.
     *
     * @param  string  $contact  e-posta ya da ülke kodlu telefon
     */
    public static function invite(int $orgId, string $contact, string $role, string $title = '', ?int $by = null, string $locale = ''): void
    {
        $org = self::find($orgId) ?? throw new DomainException('km_org_missing', 'Kurum bulunamadı.', 404);
        $contact = trim($contact);
        $email = Text::isEmail($contact) ? mb_strtolower($contact) : null;
        $phone = $email === null ? MemberProfile::normalizePhone($contact) : null;
        if ($email === null && ($phone === null || $phone === '')) {
            throw ValidationException::field('email', 'Geçerli bir e-posta adresi ya da ülke kodlu telefon yazın.');
        }
        if (! in_array($role, [self::MANAGER, self::MEMBER], true)) {
            throw ValidationException::field('role', 'Rol yönetici ya da üye olmalı.');
        }
        $existing = $email !== null
            ? DB::table('members')->where('email', $email)->first(['id', 'name', 'locale'])
            : DB::table('members')->where('phone', $phone)->whereNotNull('phone_verified_at')->first(['id', 'name', 'locale']);
        if ($existing && DB::table('member_org_members')->where('org_id', $orgId)->where('member_id', $existing->id)->exists()) {
            throw ValidationException::field('email', 'Bu kişi zaten kurumun üyesi.');
        }
        DB::table('member_org_invites')->where('org_id', $orgId)->where($email !== null ? 'email' : 'phone', $email ?? $phone)->delete();
        if (DB::table('member_org_invites')->where('org_id', $orgId)->where('expires_at', '>', Clock::now())->count() >= self::MAX_INVITES) {
            throw new DomainException('km_org_invites', 'Bekleyen davet çok; önce eskilerini kaldırın.', 422);
        }
        $token = bin2hex(random_bytes(24));
        DB::table('member_org_invites')->insert([
            'org_id' => $orgId, 'email' => $email, 'phone' => $phone, 'role' => $role, 'title' => mb_substr(Text::field($title), 0, 80),
            'token_hash' => hash('sha256', $token), 'invited_by' => $by, 'created_at' => Clock::now(), 'expires_at' => Clock::later('+'.self::INVITE_DAYS.' days'),
        ]);
        $locale = $existing ? (string) $existing->locale : $locale;
        $en = $locale === 'en';
        if ($email === null) {
            self::inviteSms((string) $phone, $org['name'], Members::pageUrl($locale, ['sayfa' => 'orgs', 'davet' => $token]), $en);
            if ($existing) {
                MemberNotifications::notify((int) $existing->id, 'org.invite', ($en ? 'Invitation: ' : 'Davet: ').$org['name'], '', self::accountPath($locale));
            }

            return;
        }
        SendMail::to($email, new SiteMail(
            $en ? 'Invitation: '.$org['name'] : 'Davet: '.$org['name'],
            $en ? ['Hello,', "You have been invited to join {$org['name']}. Sign in or create an account with this email address to accept. The link is valid for ".self::INVITE_DAYS.' days.']
                : ['Merhaba,', "{$org['name']} sizi aralarına davet etti. Kabul etmek için bu e-posta adresiyle giriş yapın ya da üye olun. Bağlantı ".self::INVITE_DAYS.' gün geçerlidir.'],
            [],
            ['label' => $en ? 'View invitation' : 'Daveti gör', 'url' => Members::pageUrl($locale, ['sayfa' => 'orgs', 'davet' => $token])],
            mailLocale: $locale ?: null,
        ), 'member.org_invite');
        if ($existing) {
            MemberNotifications::notify((int) $existing->id, 'org.invite', ($en ? 'Invitation: ' : 'Davet: ').$org['name'], '', self::accountPath($locale));
        }
    }

    /** Telefonla davetin SMS'i (SMS aracı yoksa ya da gönderim düşerse davet yine durur: kişi girince görür). */
    private static function inviteSms(string $phone, string $org, string $url, bool $en): void
    {
        if (! MemberPhone::available()) {
            return;
        }
        $text = $en
            ? sprintf('%s invited you to join. Sign in with this phone number to accept: %s', $org, $url)
            : sprintf('%s sizi davet etti. Kabul etmek için bu numarayla giriş yapın: %s', $org, $url);
        try {
            Sms::send([['to' => $phone, 'name' => '']], $text, 'member.org_invite');
        } catch (Throwable $e) {
            Log::warning('Kurum daveti SMS ile gönderilemedi: '.$e->getMessage());
        }
    }

    /** Bağlantıdaki anahtarla kabul (üyenin doğrulanmış e-postası ya da telefonu davetinkiyle aynı olmalı). */
    public static function accept(string $token, array $member): array
    {
        $invite = DB::table('member_org_invites')->where('token_hash', hash('sha256', $token))->where('expires_at', '>', Clock::now())->first();
        if (! $invite) {
            throw ValidationException::field('token', 'Davet geçersiz ya da süresi dolmuş.');
        }

        return self::join($invite, $member);
    }

    /** Kurumlarım'daki davetten kabul (davet üyenin doğrulanmış e-postasına gelmiş olmalı). */
    public static function acceptInvite(int $inviteId, array $member): array
    {
        $invite = DB::table('member_org_invites')->where('id', $inviteId)->where('expires_at', '>', Clock::now())->first();
        if (! $invite) {
            throw new DomainException('km_org_invite_missing', 'Davet bulunamadı ya da süresi dolmuş.', 404);
        }

        return self::join($invite, $member);
    }

    /** Üyeye gelen daveti reddeder (yalnızca kendi e-postasına ya da telefonuna geleni). */
    public static function declineInvite(int $inviteId, array $member): void
    {
        if (in_array($inviteId, array_column(self::invitesFor($member), 'id'), true)) {
            DB::table('member_org_invites')->where('id', $inviteId)->delete();
        }
    }

    public static function cancelInvite(int $orgId, int $inviteId): void
    {
        DB::table('member_org_invites')->where('org_id', $orgId)->where('id', $inviteId)->delete();
    }

    /**
     * Rol ve unvan. `$actor`: işlemi yapanın rolü (null: panel). Yönetici yalnızca `member` rolündekinin unvanını
     * değiştirir; rolü sahip değiştirir. En az bir sahip kalır.
     */
    public static function setRole(int $orgId, int $memberId, ?string $role, ?string $title, ?string $actor = null): void
    {
        $current = DB::table('member_org_members')->where('org_id', $orgId)->where('member_id', $memberId)->value('role');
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
                self::keepOwner($orgId, $memberId);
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
            DB::table('member_org_members')->where('org_id', $orgId)->where('member_id', $memberId)->update($row);
        }
    }

    /** Kurumdan çıkarır. Yönetici yalnızca `member` rolündekini çıkarır; son sahip çıkarılamaz. */
    public static function remove(int $orgId, int $memberId, ?string $actor = null): void
    {
        $current = DB::table('member_org_members')->where('org_id', $orgId)->where('member_id', $memberId)->value('role');
        if (! is_string($current)) {
            throw new DomainException('km_org_not_member', 'Bu kişi kurumun üyesi değil.', 404);
        }
        if ($actor !== null && $actor !== self::OWNER && $current !== self::MEMBER) {
            throw new DomainException('km_org_forbidden', 'Yönetici yalnızca üyeleri çıkarabilir.', 403);
        }
        if ($current === self::OWNER) {
            self::keepOwner($orgId, $memberId);
        }
        DB::table('member_org_members')->where('org_id', $orgId)->where('member_id', $memberId)->delete();
    }

    /** Üyenin kurumdan ayrılması (son sahip, başka kişi varsa önce sahipliği verir; tek kişiyse kurum silinir). */
    public static function leave(int $orgId, array $member): void
    {
        $role = DB::table('member_org_members')->where('org_id', $orgId)->where('member_id', $member['id'])->value('role');
        if (! is_string($role)) {
            return;
        }
        $others = DB::table('member_org_members')->where('org_id', $orgId)->where('member_id', '!=', $member['id'])->count();
        if ($others === 0) {
            self::delete($orgId);

            return;
        }
        self::remove($orgId, (int) $member['id']);
    }

    /**
     * Hesabı silinen üye (Members::purge): sahibi olduğu kurumda başka sahip yoksa sahiplik en eski yöneticiye, yoksa en
     * eski üyeye geçer; kimse kalmazsa kurum silinir. Davetleri gider.
     */
    public static function purgeMember(int $memberId): void
    {
        $owned = DB::table('member_org_members')->where('member_id', $memberId)->where('role', self::OWNER)->pluck('org_id')->map('intval')->all();
        foreach ($owned as $orgId) {
            if (DB::table('member_org_members')->where('org_id', $orgId)->where('role', self::OWNER)->where('member_id', '!=', $memberId)->exists()) {
                continue;
            }
            $heir = DB::table('member_org_members')->where('org_id', $orgId)->where('member_id', '!=', $memberId)
                ->orderByRaw("CASE role WHEN 'manager' THEN 0 ELSE 1 END")->orderBy('id')->value('member_id');
            if ($heir === null) {
                self::delete($orgId);
            } else {
                DB::table('member_org_members')->where('org_id', $orgId)->where('member_id', $heir)->update(['role' => self::OWNER]);
            }
        }
        DB::table('member_org_members')->where('member_id', $memberId)->delete();
        DB::table('member_org_invites')->where('invited_by', $memberId)->update(['invited_by' => null]);
    }

    // ------------------------------------------------------------ yardımcılar

    /** Davet kabulü: e-posta eşleşmesi, üyelik, davetin silinmesi. */
    private static function join(object $invite, array $member): array
    {
        if ((string) ($invite->phone ?? '') !== '') {
            // Telefonla davet: üyenin doğrulanmış telefonu davetinkiyle aynı olmalı.
            if (empty($member['phone_verified'])) {
                throw new DomainException('km_org_verify_phone', 'Daveti kabul etmek için önce telefonunuzu doğrulayın.', 403);
            }
            if ((string) ($member['phone'] ?? '') !== (string) $invite->phone) {
                throw new DomainException('km_org_invite_phone', 'Bu davet başka bir telefon numarasına gönderildi.', 403);
            }
        } else {
            if (empty($member['verified'])) {
                throw new DomainException('km_org_verify', 'Daveti kabul etmek için önce e-posta adresinizi doğrulayın.', 403);
            }
            if (mb_strtolower((string) $member['email']) !== (string) $invite->email) {
                throw new DomainException('km_org_invite_email', 'Bu davet başka bir e-posta adresine gönderildi.', 403);
            }
        }
        $org = self::find((int) $invite->org_id);
        if ($org === null || $org['status'] !== 'active') {
            throw new DomainException('km_org_invite_missing', 'Davet bulunamadı ya da süresi dolmuş.', 404);
        }
        if (! DB::table('member_org_members')->where('org_id', $invite->org_id)->where('member_id', $member['id'])->exists()) {
            DB::table('member_org_members')->insert([
                'org_id' => $invite->org_id, 'member_id' => $member['id'], 'role' => (string) $invite->role, 'title' => (string) $invite->title, 'created_at' => Clock::now(),
            ]);
        }
        DB::table('member_org_invites')->where('id', $invite->id)->delete();

        return $org;
    }

    private static function keepOwner(int $orgId, int $memberId): void
    {
        if (! DB::table('member_org_members')->where('org_id', $orgId)->where('role', self::OWNER)->where('member_id', '!=', $memberId)->exists()) {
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
    private static function slug(string $name): string
    {
        $base = mb_substr(Text::slug($name), 0, 70) ?: 'kurum';
        $slug = $base;
        for ($i = 2; DB::table('member_orgs')->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    /** Bildirimin bağlantısı: Hesabım › Kurumlarım (sitenin içinde, göreli adres). */
    private static function accountPath(string $locale): string
    {
        $url = Members::pageUrl($locale, ['sayfa' => 'orgs']);

        return (string) preg_replace('#^https?://[^/]+#', '', $url);
    }

    private static function row(object $row): array
    {
        return [
            'id' => (int) $row->id, 'name' => (string) $row->name, 'slug' => (string) $row->slug, 'status' => (string) $row->status,
            'created_at' => Clock::local((string) $row->created_at),
            'members' => DB::table('member_org_members')->where('org_id', $row->id)->count(),
        ];
    }
}
