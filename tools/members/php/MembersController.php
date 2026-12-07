<?php

namespace Kodmob\Members;

use App\Core\Exceptions\DomainException;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use App\Core\Modules;
use App\Core\Portal\PortalRegistry;
use App\Core\Push\Fcm;
use App\Core\Push\PushSubscriptions;
use App\Core\Push\VapidKeys;
use App\Core\Support\Clock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Kodmob\Commerce\CommerceText;
use Kodmob\Commerce\Money;
use Symfony\Component\HttpFoundation\Cookie;
use Throwable;

/**
 * Site üyeliği uçları (ziyaretçi; oturum `km_member` çerezinde). Yanıtlar saklanmaz (no-store).
 *
 *   GET  /members/me                    { member | null, google }
 *   POST /members/register | login      → { member } + çerez
 *   POST /members/logout
 *   POST /members/verify  { token }     · POST /members/verify/resend
 *   POST /members/forgot  { email }     · POST /members/reset { token, password }
 *   PUT  /members/me      { name, username, phone, avatar, values, privacy }  profil (MemberProfile)
 *   POST /members/password { current, password }
 *   GET  /members/notifications · POST /members/notifications/read { id? }   üyenin bildirimleri (MemberNotifications)
 *   POST /members/phone/code · POST /members/phone/verify { code }        telefonu SMS koduyla doğrula (MemberPhone)
 *   POST /members/forgot/sms { phone } · POST /members/reset/sms { phone, code, password }   şifremi unuttum, SMS ile
 *   POST /members/phone/start { phone } · POST /members/phone/enter { phone, code, name?, email?, password?, consent? }
 *                                       telefonla üyelik ve giriş (SMS kodu; e-postasız üye olabilir)
 *   POST /members/delete  { password, confirm }
 *   GET  /members/orders                doğrulanmış e-postanın siparişleri
 *   GET  /members/google  → Google      · GET /members/google/callback → /hesap/   (`?link=1`: oturumdaki hesaba bağla)
 *   GET  /members/apple   → Apple       · POST /members/apple/callback → /hesap/    (Apple form_post ile döner)
 *   POST /members/unlink  { provider }  bağlı hesabı kaldır (son giriş yöntemi kaldırılamaz)
 *   POST /members/push/subscribe | unsubscribe   üyenin anlık bildirim aboneliği
 */
final class MembersController extends Controller
{
    public function me(Request $request): JsonResponse
    {
        $member = Members::current($request);
        $org = null;
        if ($member !== null && Organizations::enabled()) {
            $orgs = Organizations::forMember((int) $member['id']);
            if ($orgs !== []) {
                $first = $orgs[0];
                $org = ['id' => $first['id'], 'name' => $first['name'], 'role' => $first['role'], 'title' => $first['title']];
            }
        }
        $access = $member ? PortalRegistry::resolveAccess($member, $org) : ['roles' => [], 'permissions' => [], 'landing' => null];

        return $this->json([
            'member' => $member ? Members::present($member) : null,
            'roles' => $access['roles'],
            'permissions' => $access['permissions'],
            'org' => $org,
            'landing' => $access['landing'],
            'google' => GoogleLogin::enabled(),
            'apple' => AppleLogin::enabled(),
            // SMS ile doğrulama, telefonla giriş ve SMS ile şifre yenileme (MemberPhone).
            'sms' => MemberPhone::available(),
            // Telefonla üyelik ve giriş (SMS koduyla; ayar members.phone_signup).
            'phone_signup' => MemberPhone::signupOpen(),
            // Okunmamış bildirimler (başlıktaki üye bağlantısı, Hesabım › Bildirimler).
            'unread' => $member ? MemberNotifications::unread((int) $member['id']) : 0,
            // Sipariş bildirimleri (anlık bildirim): sitenin açık anahtarı.
            'push_key' => $member ? VapidKeys::publicKey() : null,
            // Telefon uygulaması (Capacitor) FCM jetonuyla kaydolabilir mi (Sistem Ayarları › Anlık bildirim).
            'fcm' => $member !== null && Fcm::configured(),
            // Profil (MemberProfile): kullanıcı adı, telefon, avatar, alanlar, gizlilik ve alanların şeması.
            'profile' => $member ? MemberProfile::of($member) : null,
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $member = Members::register($this->input($request), $request);

        return $this->json(['member' => Members::present($member)], Members::startSession($member['id'], $request));
    }

    public function login(Request $request): JsonResponse
    {
        $member = Members::login($this->input($request));

        return $this->json(['member' => Members::present($member)], Members::startSession($member['id'], $request));
    }

    public function logout(Request $request): JsonResponse
    {
        return $this->json(['ok' => true], Members::endSession($request));
    }

    public function verify(Request $request): JsonResponse
    {
        $member = Members::verify((string) ($this->input($request)['token'] ?? ''));
        $current = Members::current($request);

        return $this->json(['member' => $current && $current['id'] === $member['id'] ? Members::present($member) : null]);
    }

    public function resend(Request $request): JsonResponse
    {
        Members::sendVerification($this->member($request)['id']);

        return $this->json(['ok' => true]);
    }

    public function forgot(Request $request): JsonResponse
    {
        Members::forgot((string) ($this->input($request)['email'] ?? ''));

        return $this->json(['ok' => true]);
    }

    public function reset(Request $request): JsonResponse
    {
        $body = $this->input($request);
        $member = Members::reset((string) ($body['token'] ?? ''), (string) ($body['password'] ?? ''));

        return $this->json(['member' => Members::present($member)], Members::startSession($member['id'], $request));
    }

    /** Profil: ad ve MemberProfile'ın alanları; yalnızca gönderilen alanlar değişir. */
    public function update(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $input = $this->input($request);
        $given = array_intersect_key(self::profileSchema()->validate($input), $input);
        if (isset($given['name'])) {
            $member = Members::updateProfile($member, ['name' => $given['name']]);
        }
        MemberProfile::save($member, $given + array_intersect_key($input, array_flip(['values', 'privacy'])));
        $member = Members::find((int) $member['id']) ?? $member;

        return $this->json(['member' => Members::present($member), 'profile' => MemberProfile::of($member)]);
    }

    public function notifications(Request $request): JsonResponse
    {
        return $this->json(MemberNotifications::list((int) $this->member($request)['id']));
    }

    /** Okundu say: `id` verilirse o bildirim, verilmezse hepsi. */
    public function notificationsRead(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $id = (int) self::readSchema()->validate($this->input($request))['id'];
        MemberNotifications::markRead((int) $member['id'], $id > 0 ? [$id] : null);

        return $this->json(['unread' => MemberNotifications::unread((int) $member['id'])]);
    }

    public static function readSchema(): Schema
    {
        return Schema::object(['id' => Field::integer()->optional()->min(0)->default(0)->describe('Bildirimin kimliği; boş ya da 0: hepsi.')]);
    }

    public function phoneCode(Request $request): JsonResponse
    {
        MemberPhone::sendCode($this->member($request));

        return $this->json(['ok' => true, 'minutes' => MemberPhone::MINUTES]);
    }

    public function phoneVerify(Request $request): JsonResponse
    {
        $member = $this->member($request);
        MemberPhone::verify($member, (string) self::codeSchema()->validate($this->input($request))['code']);

        return $this->json(['member' => Members::present($member), 'profile' => MemberProfile::of($member)]);
    }

    public function forgotSms(Request $request): JsonResponse
    {
        MemberPhone::forgot((string) self::phoneSchema()->validate($this->input($request))['phone']);

        // Numaranın kayıtlı olup olmadığı söylenmez.
        return $this->json(['ok' => true, 'minutes' => MemberPhone::MINUTES]);
    }

    public function resetSms(Request $request): JsonResponse
    {
        $body = self::resetSmsSchema()->validate($this->input($request));
        $member = MemberPhone::reset($body['phone'], $body['code'], (string) ($this->input($request)['password'] ?? ''));

        return $this->json(['member' => Members::present($member)], Members::startSession((int) $member['id'], $request));
    }

    /** Telefonla üyelik / giriş: koda numara üye olsun olmasın aynı yanıt (kimin üye olduğu anlaşılmaz). */
    public function phoneStart(Request $request): JsonResponse
    {
        if (! MemberPhone::signupOpen()) {
            throw new DomainException('km_member_phone_off', 'Bu sitede telefonla üyelik kapalı.', 409);
        }
        $body = self::phoneSchema()->validate($this->input($request));
        MemberPhone::sendEnterCode($body['phone'], (string) ($this->input($request)['locale'] ?? ''));

        return $this->json(['ok' => true, 'minutes' => MemberPhone::MINUTES]);
    }

    /** Kodla giriş; numara üye değilse üye olur (ad ve onay; eksikse 422 `name`, kod harcanmaz). */
    public function phoneEnter(Request $request): JsonResponse
    {
        $input = $this->input($request);
        $member = Members::enterByPhone(self::phoneEnterSchema()->validate($input) + array_intersect_key($input, array_flip(['locale'])));

        return $this->json(['member' => Members::present($member)], Members::startSession((int) $member['id'], $request));
    }

    public static function phoneEnterSchema(): Schema
    {
        return self::phoneSchema()->with([
            'code' => Field::string('SMS ile gelen 6 haneli kodu yazın.')->max(12)->describe('SMS ile gelen 6 haneli kod.'),
            'name' => Field::string()->optional()->max(120)->describe('Yeni üyede ad (gerekli); kayıtlı numarada yok sayılır.'),
            'email' => Field::string()->optional()->max(190)->describe('Yeni üyede isteğe bağlı e-posta (doğrulama e-postası gider).'),
            'password' => Field::string()->optional()->max(200)->describe('Yeni üyede isteğe bağlı şifre (panel kurallarıyla).'),
            'consent' => Field::boolean()->optional()->describe('Yeni üyede üyelik onayı (gerekli).'),
        ]);
    }

    public static function codeSchema(): Schema
    {
        return Schema::object(['code' => Field::string('SMS ile gelen 6 haneli kodu yazın.')->max(12)->describe('SMS ile gelen 6 haneli kod.')]);
    }

    public static function phoneSchema(): Schema
    {
        return Schema::object(['phone' => Field::string('Telefon numaranızı yazın.')->max(30)->describe('Doğrulanmış telefon numarası.')]);
    }

    public static function resetSmsSchema(): Schema
    {
        return self::phoneSchema()->with([
            'code' => Field::string('SMS ile gelen 6 haneli kodu yazın.')->max(12)->describe('SMS ile gelen 6 haneli kod.'),
            'password' => Field::string('Yeni şifrenizi yazın.')->max(200)->describe('Yeni şifre (panel kurallarıyla).'),
        ]);
    }

    /** `PUT /members/me` gövdesi; `values` (projenin alanları) ve `privacy` (alan → herkese açık) serviste denetlenir. */
    public static function profileSchema(): Schema
    {
        return Schema::object([
            'name' => Field::string('Adınızı yazın.')->optional()->max(120)->describe('Görünen ad.'),
            'username' => Field::string()->optional()->max(40)->lower()->describe('Profil adresi: küçük harf, rakam ve tire (3–40).'),
            'phone' => Field::string()->optional()->max(30)->describe('Ülke koduyla telefon; boş bırakılabilir (Üyelik › telefon zorunlu değilse).'),
            'avatar' => Field::integer()->optional()->min(0)->describe('Üyenin yüklediği görselin kimliği (/members/media); 0 kaldırır.'),
        ]);
    }

    /** Şifre değiştirme; şifresi olmayan hesapta (telefon, Google, Apple ile gelen) `current` olmadan belirleme. */
    public function password(Request $request): JsonResponse
    {
        $body = $this->input($request);
        $member = $this->member($request);
        $member['has_password']
            ? Members::changePassword($member, (string) ($body['current'] ?? ''), (string) ($body['password'] ?? ''))
            : Members::setPassword($member, (string) ($body['password'] ?? ''));

        return $this->json(['ok' => true]);
    }

    public function delete(Request $request): JsonResponse
    {
        Members::delete($this->member($request), $this->input($request));

        return $this->json(['ok' => true], Members::cookie('', $request, true));
    }

    /** Siparişlerim: yalnızca doğrulanmış e-postanın siparişleri (Mağaza paketi açıksa; sınıfları ondan). */
    public function orders(Request $request): JsonResponse
    {
        $member = $this->member($request);
        if (! $member['verified'] || ! Modules::enabled('commerce')) {
            return $this->json(['items' => []]);
        }
        $items = DB::table('commerce_orders')->where('customer_email', $member['email'])->orderByDesc('id')->limit(50)->get()
            ->map(static fn ($o) => [
                'number' => (string) $o->number, 'date' => (string) Clock::local((string) $o->created_at), 'status' => (string) $o->status,
                'statusLabel' => CommerceText::get('status.'.$o->status, $member['locale'] ?: 'tr'), 'total' => Money::format((int) $o->total, (string) $o->currency), 'url' => null,
            ])->all();

        return $this->json(['items' => $items]);
    }

    public function google(Request $request): RedirectResponse
    {
        return $this->startOAuth($request, 'google', GoogleLogin::enabled(), GoogleLogin::authorizeUrl(...), GoogleLogin::STATE_COOKIE, Cookie::SAMESITE_LAX);
    }

    public function googleCallback(Request $request): RedirectResponse
    {
        return $this->finishOAuth($request, 'google', GoogleLogin::STATE_COOKIE, Cookie::SAMESITE_LAX, (string) $request->query('state', ''), (string) $request->query('code', ''),
            static function (string $code) {
                $google = GoogleLogin::exchange($code);

                return [$google['sub'], $google['email'], $google['name']];
            });
    }

    public function apple(Request $request): RedirectResponse
    {
        // Apple dönüşü siteler arası POST: durum çerezi SameSite=None (yalnızca https).
        return $this->startOAuth($request, 'apple', AppleLogin::enabled(), AppleLogin::authorizeUrl(...), AppleLogin::STATE_COOKIE, Cookie::SAMESITE_NONE);
    }

    public function appleCallback(Request $request): RedirectResponse
    {
        // Ad yalnızca ilk girişte formla gelir (`user` JSON).
        $user = json_decode((string) $request->input('user', ''), true);
        $name = trim(((string) ($user['name']['firstName'] ?? '')).' '.((string) ($user['name']['lastName'] ?? '')));

        return $this->finishOAuth($request, 'apple', AppleLogin::STATE_COOKIE, Cookie::SAMESITE_NONE, (string) $request->input('state', ''), (string) $request->input('code', ''),
            static function (string $code) use ($name) {
                $apple = AppleLogin::exchange($code);

                return [$apple['sub'], $apple['email'], $name];
            });
    }

    /** Bağlı hesabı kaldırır (Hesabım › Bağlı hesaplar). */
    public function unlink(Request $request): JsonResponse
    {
        $member = $this->member($request);
        Members::unlink($member, (string) self::unlinkSchema()->validate($this->input($request))['provider']);

        return $this->json(['member' => Members::present(Members::find((int) $member['id']) ?? $member)]);
    }

    public static function unlinkSchema(): Schema
    {
        return Schema::object(['provider' => Field::enum(static fn () => array_keys(Members::PROVIDERS), 'Geçersiz hesap.')->describe('google ya da apple.')]);
    }

    /**
     * Sosyal girişin başı: `state` (rastgele, dil, kip) kısa ömürlü çerezde. `?link=1` ve oturum varsa kip bağlama:
     * bağlanacak üye sunucuda tutulur (Apple'ın POST dönüşünde oturum çerezi gelmez).
     */
    private function startOAuth(Request $request, string $provider, bool $enabled, \Closure $authorizeUrl, string $cookie, string $sameSite): RedirectResponse
    {
        $locale = preg_replace('/[^a-z-]/', '', (string) $request->query('locale', '')) ?? '';
        if (! $enabled) {
            return redirect(Members::pageUrl($locale, [$provider => 'hata']));
        }
        $member = $request->boolean('link') ? Members::current($request) : null;
        $state = bin2hex(random_bytes(16)).'.'.$locale.'.'.($member ? 'link' : 'login');
        if ($member) {
            Cache::put('km-member-link:'.hash('sha256', $state), (int) $member['id'], 600);
        }

        return redirect($authorizeUrl($state))
            ->withCookie(new Cookie($cookie, $state, now()->addMinutes(10), '/api/v1/members/'.$provider, null, $request->isSecure() || $sameSite === Cookie::SAMESITE_NONE, true, false, $sameSite));
    }

    /**
     * Sosyal girişin dönüşü: `state` çerezle eşleşmeli (CSRF). Bağlama kipinde hesap o üyeye bağlanır; değilse giriş
     * (yoksa üyelik) ve oturum.
     *
     * @param  \Closure(string):array{0:string,1:string,2:string}  $exchange  kod → [kimlik, e-posta, ad]
     */
    private function finishOAuth(Request $request, string $provider, string $cookie, string $sameSite, string $state, string $code, \Closure $exchange): RedirectResponse
    {
        [, $locale, $mode] = explode('.', $state.'..');
        $forget = new Cookie($cookie, '', 1, '/api/v1/members/'.$provider, null, $request->isSecure() || $sameSite === Cookie::SAMESITE_NONE, true, false, $sameSite);
        $fail = fn (string $reason = 'hata') => redirect(Members::pageUrl($locale, [$provider => $reason]))->withCookie($forget);
        if ($state === '' || $code === '' || ! hash_equals((string) $request->cookie($cookie, ''), $state)) {
            return $fail();
        }
        $linkTo = $mode === 'link' ? Cache::pull('km-member-link:'.hash('sha256', $state)) : null;
        try {
            [$sub, $email, $name] = $exchange($code);
            if ($linkTo !== null) {
                Members::link((int) $linkTo, $provider, $sub);

                return redirect(Members::pageUrl($locale, [$provider => 'baglandi']))->withCookie($forget);
            }
            $member = Members::fromProvider($provider, $sub, $email, $name, $locale);
        } catch (DomainException $e) {
            return $fail($e->errorCode() === 'km_member_linked_elsewhere' ? 'baska' : 'hata');
        } catch (Throwable $e) {
            Log::warning('[Kodmob üyelik] '.$provider.': '.$e->getMessage());

            return $fail();
        }
        $session = Members::startSession($member['id'], $request);

        return redirect(Members::pageUrl($locale))->withCookie($forget)->withCookie($session)->withCookie(Members::hint($session));
    }

    public function pushSubscribe(Request $request): JsonResponse
    {
        PushSubscriptions::save('member', $this->member($request)['id'], $this->input($request), (string) $request->userAgent());

        return $this->json(['subscribed' => true]);
    }

    public function pushUnsubscribe(Request $request): JsonResponse
    {
        $endpoint = trim((string) ($this->input($request)['endpoint'] ?? ''));
        PushSubscriptions::remove('member', $this->member($request)['id'], $endpoint !== '' ? $endpoint : null);

        return $this->json(['subscribed' => false]);
    }

    /** Oturumdaki üye; yoksa 401. */
    private function member(Request $request): array
    {
        return Members::current($request) ?? throw new DomainException('km_member_unauthenticated', 'Oturumunuz kapanmış. Yeniden giriş yapın.', 401);
    }

    private function json(array $data, ?Cookie $cookie = null): JsonResponse
    {
        $response = $this->noStore($data);

        return $cookie ? $response->withCookie($cookie)->withCookie(Members::hint($cookie)) : $response;
    }
}
