<?php

namespace Kodmob\Members;

use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Modules;
use App\Core\Security\OneTimeCode;
use App\Core\Settings\SettingsService;
use App\Core\Sms\Sms;
use App\Core\Sms\SmsSettings;
use App\Core\Support\Clock;
use App\Modules\Auth\Services\PasswordPolicy;
use App\Modules\Site\SiteProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Telefonla doğrulama ve şifre yenileme (Faz 3.3; SMS aracı `sms` ayarlıysa). 6 haneli kod SMS ile gider, 10 dakika
 * geçerli; yalnızca özeti saklanır (`member_tokens`). Kötüye kullanıma karşı: üye / numara başına saatte 3 gönderim,
 * kod başına 5 deneme (sonra kod geçersiz). Doğrulanmış telefonla giriş de yapılır (Members::login).
 *
 * - `phone`: Hesabım'da yazılan numaranın doğrulanması (numara değişince doğrulama düşer: MemberProfile::save).
 * - `sms-reset`: şifremi unuttum, SMS ile (yalnızca doğrulanmış numaraya; numaranın kayıtlı olup olmadığı söylenmez).
 * - `enter`: telefonla üyelik ve giriş (ayar `members.phone_signup`): kod üyeye değil numaraya bağlı (üye kimliği 0),
 *   numara üye olsun olmasın aynı yanıt; e-postası olmayan üye olabilir (Members::enterByPhone).
 */
final class MemberPhone
{
    public const MINUTES = 10;

    /** Telefonla üyelik ve giriş (SMS koduyla): ayar, varsayılan açık (SMS ayarlıysa görünür). */
    public const SIGNUP = 'members.phone_signup';

    public const ENTER = 'enter';

    private const SENDS_PER_HOUR = 3;

    /** Telefonla giriş kodu: bir IP adresinden saatte en çok (numaralar toplamı). */
    private const IP_SENDS_PER_HOUR = 30;

    private const TRIES = 5;

    /** Sitede SMS ile doğrulama var mı (araç açık; birincil ya da yedek sağlayıcı ayarlı). */
    public static function available(): bool
    {
        return Modules::enabled('sms') && SmsSettings::enabled();
    }

    /** Telefonla üyelik ve giriş açık mı: ayar açık ve SMS gönderilebiliyor. */
    public static function signupOpen(): bool
    {
        return SettingsService::instance()->bool(self::SIGNUP) && self::available();
    }

    /**
     * Telefonla giriş / kayıt kodu: numara üye olsun olmasın aynı davranış (kimin üye olduğu anlaşılmaz). Numara başına
     * saatte 3 gönderim, kod 10 dakika. Paketin kendi giriş akışı da kullanır (`checkEnterCode` ile).
     *
     * @return string numaranın ülke kodlu hali
     */
    public static function sendEnterCode(string $phone, string $locale = ''): string
    {
        $normal = self::phone($phone);
        $row = self::verifiedMember($normal);
        self::send(0, $normal, (string) ($row->name ?? ''), $row ? (string) $row->locale : $locale, self::ENTER);

        return $normal;
    }

    /**
     * Telefonla giriş kodu doğru mu. `consume: false` kodu harcamaz (yeni üyeden eksik alan istenirken kod geçerli
     * kalsın); yanlış deneme her durumda sayılır, numara başına 5 denemeden sonra 10 dakika kapalı.
     */
    public static function checkEnterCode(string $phone, string $code, bool $consume = true): bool
    {
        $normal = MemberProfile::normalizePhone($phone);

        return $normal !== null && $normal !== '' && self::redeem(0, $normal, self::ENTER, $code, $consume);
    }

    /** Ülke kodlu numara ya da alan hatası. */
    public static function phone(string $phone): string
    {
        $normal = MemberProfile::normalizePhone($phone);
        if ($normal === null || $normal === '') {
            throw ValidationException::field('phone', 'Telefonu ülke koduyla yazın, ör. +90 532 000 00 00.');
        }

        return $normal;
    }

    /** Üyenin telefonuna doğrulama kodu. */
    public static function sendCode(array $member): void
    {
        $row = DB::table('members')->where('id', $member['id'])->first();
        if ((string) ($row->phone ?? '') === '') {
            throw ValidationException::field('phone', 'Önce telefon numaranızı kaydedin.');
        }
        if ($row->phone_verified_at !== null) {
            throw ValidationException::field('phone', 'Telefonunuz zaten doğrulanmış.');
        }
        self::send((int) $row->id, (string) $row->phone, (string) $row->name, (string) $row->locale, 'phone');
    }

    public static function verify(array $member, string $code): void
    {
        $row = DB::table('members')->where('id', $member['id'])->first();
        if (! self::redeem((int) $row->id, (string) $row->phone, 'phone', $code)) {
            throw ValidationException::field('code', 'Kod hatalı ya da süresi dolmuş.');
        }
        DB::table('members')->where('id', $row->id)->update(['phone_verified_at' => Clock::now(), 'updated_at' => Clock::now()]);
    }

    /** Şifremi unuttum (SMS): numara doğrulanmış bir üyeninse kod gider; değilse sessizce hiçbir şey olmaz. */
    public static function forgot(string $phone): void
    {
        $row = self::verifiedMember($phone);
        if ($row) {
            self::send((int) $row->id, (string) $row->phone, (string) $row->name, (string) $row->locale, 'sms-reset');
        }
    }

    /** @return array<string,mixed> üye */
    public static function reset(string $phone, string $code, string $password): array
    {
        $row = self::verifiedMember($phone);
        if (! $row || ! self::redeem((int) $row->id, (string) $row->phone, 'sms-reset', $code)) {
            throw ValidationException::field('code', 'Kod hatalı ya da süresi dolmuş.');
        }
        PasswordPolicy::assert($password, (string) ($row->email ?? ''));
        DB::table('members')->where('id', $row->id)->update(['password' => Hash::make($password), 'updated_at' => Clock::now()]);
        // Bütün oturumlar kapanır (şifre ele geçmiş olabilir).
        DB::table('member_sessions')->where('member_id', $row->id)->delete();

        return Members::find((int) $row->id) ?? [];
    }

    /** Doğrulanmış numaranın etkin üyesi. */
    public static function verifiedMember(string $phone): ?object
    {
        $phone = MemberProfile::normalizePhone($phone);

        return $phone ? DB::table('members')->where('phone', $phone)->whereNotNull('phone_verified_at')->where('status', 'active')->first() : null;
    }

    private static function send(int $memberId, string $phone, string $name, string $locale, string $purpose): void
    {
        if (! self::available()) {
            throw new DomainException('km_member_sms_off', 'Bu sitede SMS ile doğrulama kapalı.', 409);
        }
        // Numaraya bağlı kodda (üye kimliği 0) üye anahtarı yok (bütün sitenin sınırı olurdu): numara başına saatte 3,
        // bir ağdan saatte IP_SENDS_PER_HOUR (SMS'le başkasına masraf çıkarmaya karşı; aynı ağdaki apartmana yetecek kadar).
        $keys = $memberId > 0 ? ['km-member-sms|member:'.$memberId, 'km-member-sms|phone:'.$phone] : ['km-member-sms|phone:'.$phone];
        if (($memberId === 0 && ! OneTimeCode::allowSend(['km-member-sms|ip:'.request()->ip()], self::IP_SENDS_PER_HOUR))
            || ! OneTimeCode::allowSend($keys, self::SENDS_PER_HOUR)) {
            throw new DomainException('km_member_sms_rate', 'Çok sık kod istendi. Bir saat sonra yeniden deneyin.', 429);
        }
        $code = OneTimeCode::digits();
        // Numaraya bağlı kod (üye kimliği 0): ötekilerin kodları silinmez; aynı numaranın eski kodu süresiyle düşer.
        if ($memberId > 0) {
            DB::table('member_tokens')->where('member_id', $memberId)->where('purpose', $purpose)->delete();
        }
        DB::table('member_tokens')->insert([
            'member_id' => $memberId, 'purpose' => $purpose, 'token_hash' => self::hash($memberId, $phone, $purpose, $code),
            'created_at' => Clock::now(), 'expires_at' => Clock::later('+'.self::MINUTES.' minutes'),
        ]);
        RateLimiter::clear(self::triesKey($memberId, $purpose, $phone));
        // Kodun süresi içinde yeniden istenen kod yedek sağlayıcıdan başlar: birincil (ör. httpSMS) isteği kabul edip
        // telefon kapalı olduğu için göndermemiş olabilir; bu yanıtta görünmez (SmsSettings zinciri).
        $recent = 'km-member-sms|recent:'.$purpose.':'.$phone;
        $again = RateLimiter::attempts($recent) > 0;
        RateLimiter::hit($recent, self::MINUTES * 60);
        $site = SiteProfile::name();
        $text = $locale === 'en'
            ? sprintf('%s verification code: %s. Valid for %d minutes. Do not share it.', $site, $code, self::MINUTES)
            : sprintf('%s doğrulama kodunuz: %s. %d dakika geçerlidir, kimseyle paylaşmayın.', $site, $code, self::MINUTES);
        Sms::send([['to' => $phone, 'name' => $name]], $text, 'member.'.$purpose, fallbackFirst: $again);
    }

    /**
     * Kod doğruysa harcanır (`consume: false`: yalnızca bakılır); yanlış denemeler sayılır, sınırda kod silinir.
     * Numaraya bağlı kodda (üye kimliği 0) yalnızca o kod silinir; sınırda numara 10 dakika denenemez.
     */
    private static function redeem(int $memberId, string $phone, string $purpose, string $code, bool $consume = true): bool
    {
        $key = self::triesKey($memberId, $purpose, $phone);
        $code = OneTimeCode::clean($code);
        $hash = self::hash($memberId, $phone, $purpose, $code);
        $found = $code !== '' && ! RateLimiter::tooManyAttempts($key, self::TRIES)
            && DB::table('member_tokens')->where('member_id', $memberId)->where('purpose', $purpose)->where('token_hash', $hash)->where('expires_at', '>', Clock::now())->exists();
        if (! $found) {
            RateLimiter::hit($key, self::MINUTES * 60);
            if ($memberId > 0 && RateLimiter::tooManyAttempts($key, self::TRIES)) {
                DB::table('member_tokens')->where('member_id', $memberId)->where('purpose', $purpose)->delete();
            }

            return false;
        }
        if (! $consume) {
            return true;
        }
        $memberId > 0
            ? DB::table('member_tokens')->where('member_id', $memberId)->where('purpose', $purpose)->delete()
            : DB::table('member_tokens')->where('token_hash', $hash)->delete();
        RateLimiter::clear($key);

        return true;
    }

    private static function triesKey(int $memberId, string $purpose, string $phone = ''): string
    {
        return 'km-member-code|'.$purpose.'|'.($memberId > 0 ? $memberId : 'phone:'.$phone);
    }

    private static function hash(int $memberId, string $phone, string $purpose, string $code): string
    {
        return OneTimeCode::bound($code, $memberId, $phone, $purpose);
    }
}
