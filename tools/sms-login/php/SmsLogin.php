<?php

namespace Kodmob\SmsLogin;

use App\Core\Content\Locales;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\MessageCatalog;
use App\Core\Http\UiLanguage;
use App\Core\Security\OneTimeCode;
use App\Core\Security\Roles;
use App\Core\Sms\Sms;
use App\Core\Sms\SmsSettings;
use App\Core\Support\Clock;
use App\Core\Support\Phone;
use App\Core\Support\Text;
use App\Modules\Account\Registration;
use App\Modules\Auth\Models\User;
use App\Modules\Site\SiteProfile;
use App\Modules\Users\Usernames;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Telefonla giriş ve kayıt (6.0 aşama 3g1, K61; giriş yöntemi `sms`, türü `code`). Kod numaraya bağlıdır, kişiye değil:
 * numara kayıtlı olsun olmasın aynı yanıt (kimin hesabı olduğu anlaşılmaz). Kod 10 dakika, yalnızca özeti önbellekte;
 * numara başına 5 yanlış denemede düşer. Gönderim numara başına saatte 3, ağ (IP) başına saatte 30 (başkasına SMS
 * masrafı çıkarmaya karşı; aynı ağdaki apartmana yetecek kadar). Kodun süresi içinde yeniden istenen kod yedek
 * sağlayıcıdan başlar.
 *
 * Giriş doğrulanmış telefonla olur. Numaranın hesabı yoksa ve kayıt açıksa kod doğrulandıktan sonra ad ve onay istenir
 * (kod harcanmaz), hesap Üye olarak açılır (onaylı kayıtta onay bekler); telefonu doğrulanmış sayılır.
 */
final class SmsLogin
{
    public const MINUTES = 10;

    private const TRIES = 5;

    private const SENDS_PER_HOUR = 3;

    private const IP_SENDS_PER_HOUR = 30;

    /** Sitede SMS gönderilebiliyor mu (sağlayıcı ayarlı). */
    public static function available(): bool
    {
        try {
            return SmsSettings::enabled();
        } catch (Throwable) {
            return false;
        }
    }

    /** @return string numaranın ülke kodlu hali */
    public static function start(string $raw, string $ip, string $locale = ''): string
    {
        $phone = self::phone($raw);
        if (! self::available()) {
            throw new DomainException('km_sms_login_off', 'Bu sitede SMS ile giriş kapalı.', 409);
        }
        if (! OneTimeCode::allowSend(['km-sms-login|ip:'.$ip], self::IP_SENDS_PER_HOUR) || ! OneTimeCode::allowSend(['km-sms-login|phone:'.$phone], self::SENDS_PER_HOUR)) {
            throw new DomainException('km_sms_login_rate', 'Çok sık kod istendi. Bir saat sonra yeniden deneyin.', 429);
        }
        $code = OneTimeCode::digits();
        Cache::put(self::key($phone), self::hash($phone, $code), now()->addMinutes(self::MINUTES));
        RateLimiter::clear(self::triesKey($phone));
        $recent = 'km-sms-login|recent:'.$phone;
        $again = RateLimiter::attempts($recent) > 0;
        RateLimiter::hit($recent, self::MINUTES * 60);
        $user = self::owner($phone);
        $lang = $user ? UiLanguage::of($user) : (Locales::valid($locale) ? $locale : UiLanguage::of(null));
        $text = UiLanguage::using($lang, static fn () => MessageCatalog::format('{site} doğrulama kodunuz: {code}. {count} dakika geçerlidir, kimseyle paylaşmayın.', [
            'site' => SiteProfile::name(), 'code' => $code, 'count' => self::MINUTES,
        ]));
        Sms::send([['to' => $phone, 'name' => (string) ($user->display_name ?? '')]], $text, 'account.sms_login', fallbackFirst: $again);

        return $phone;
    }

    /**
     * Kodla giriş: hesabı olan numarada kişi; yoksa kayıt (ad ve onay gerekir, yoksa kod harcanmadan `km_sms_signup`).
     *
     * @param  array{phone:string,code:string,name?:?string,consent?:?bool,locale?:?string}  $input
     */
    public static function enter(array $input): User
    {
        $phone = self::phone((string) $input['phone']);
        if (! self::check($phone, (string) $input['code'])) {
            throw ValidationException::field('code', 'Kod hatalı ya da süresi dolmuş. Yeni kod isteyin.');
        }
        $user = self::owner($phone);
        if ($user) {
            self::consume($phone);

            return $user;
        }
        $mode = Registration::mode();
        if ($mode === Registration::CLOSED) {
            self::consume($phone);
            throw new DomainException('km_registration_closed', 'Bu numarayla hesap yok ve bu sitede kayıt kapalı.', 403);
        }
        $name = mb_substr(Text::field((string) ($input['name'] ?? '')), 0, 120);
        $errors = [];
        if (mb_strlen($name) < 2) {
            $errors['name'] = 'Adınızı yazın.';
        }
        if (empty($input['consent'])) {
            $errors['consent'] = 'Üye olmak için onay kutusunu işaretleyin.';
        }
        if ($errors) {
            throw new DomainException('km_sms_signup', 'Bu numarayla hesap yok: hesap açmak için adınızı yazın ve onaylayın.', 422, ['fields' => $errors]);
        }
        $user = DB::transaction(static function () use ($name, $phone, $mode, $input): User {
            $user = User::query()->create([
                'username' => Usernames::free('', $name, ''),
                'display_name' => $name,
                'email' => null,
                'password' => null,
                'phone' => $phone,
                'role' => Roles::MEMBER,
                'status' => $mode === Registration::APPROVAL ? User::PENDING : User::ACTIVE,
                'consent_at' => Clock::now(),
                'locale' => Locales::normalize((string) ($input['locale'] ?? '')),
            ]);
            $user->phone_verified_at = Clock::now();
            $user->save();

            return $user;
        });
        self::consume($phone);
        if ($mode === Registration::APPROVAL) {
            Registration::notifyPending($user);
        }

        return $user;
    }

    /** Doğrulanmış numaranın kişisi. */
    private static function owner(string $phone): ?User
    {
        return User::query()->where('phone', $phone)->whereNotNull('phone_verified_at')->first();
    }

    private static function phone(string $raw): string
    {
        $phone = Phone::e164($raw);
        if ($phone === null || $phone === '') {
            throw ValidationException::field('phone', 'Telefonu ülke koduyla yazın, ör. +90 532 000 00 00.');
        }

        return $phone;
    }

    /** Kod doğru mu (harcamaz); yanlış deneme sayılır, sınırda kod düşer. */
    private static function check(string $phone, string $code): bool
    {
        $key = self::triesKey($phone);
        $code = OneTimeCode::clean($code);
        $stored = (string) Cache::get(self::key($phone), '');
        if ($code !== '' && $stored !== '' && ! RateLimiter::tooManyAttempts($key, self::TRIES) && hash_equals($stored, self::hash($phone, $code))) {
            return true;
        }
        RateLimiter::hit($key, self::MINUTES * 60);
        if (RateLimiter::tooManyAttempts($key, self::TRIES)) {
            Cache::forget(self::key($phone));
        }

        return false;
    }

    private static function consume(string $phone): void
    {
        Cache::forget(self::key($phone));
        RateLimiter::clear(self::triesKey($phone));
    }

    private static function key(string $phone): string
    {
        return 'km-sms-login:'.hash('sha256', $phone);
    }

    private static function triesKey(string $phone): string
    {
        return 'km-sms-login|tries:'.hash('sha256', $phone);
    }

    private static function hash(string $phone, string $code): string
    {
        return OneTimeCode::bound($code, 'sms-login', $phone);
    }
}
