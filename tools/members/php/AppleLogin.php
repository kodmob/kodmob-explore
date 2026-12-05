<?php

namespace Kodmob\Members;

use App\Core\Settings\SettingsService;
use App\Core\Support\Secret;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Apple ile giriş (Sign in with Apple; OAuth 2.0 yetki kodu, OpenID Connect). Proje Ayarları › Üyelik'te Services ID,
 * Team ID, Key ID ve özel anahtar (.p8) girilince giriş formunda "Apple ile devam et" görünür. Apple Developer'da dönüş
 * adresi: `<site>/api/v1/members/apple/callback` (https gerekir).
 *
 * - Apple dönüşü siteler arası POST ile yapar (`response_mode=form_post`): `state` çerezi SameSite=None; Secure.
 * - İstemci sırrı her istekte özel anahtarla imzalanan kısa ömürlü JWT'dir (ES256).
 * - Kimlik jetonu sunucunun kendi isteğiyle (TLS, istemci sırrıyla) Apple'dan alınır; imzası ayrıca denetlenmez
 *   (OpenID Connect: jeton belirteç ucundan doğrudan geldiğinde). Kitle bizim Services ID, veren Apple olmalı.
 * - Ad yalnızca ilk girişte formla gelir (`user`); e-posta Apple'ın gizli aktarma adresi olabilir.
 */
final class AppleLogin
{
    public const CLIENT_ID = 'members.apple_client_id';

    public const TEAM_ID = 'members.apple_team_id';

    public const KEY_ID = 'members.apple_key_id';

    public const PRIVATE_KEY = 'members.apple_private_key';

    public const STATE_COOKIE = 'km_member_apple';

    private const ISSUER = 'https://appleid.apple.com';

    public static function enabled(): bool
    {
        $s = SettingsService::instance();

        return trim((string) $s->get(self::CLIENT_ID)) !== '' && trim((string) $s->get(self::TEAM_ID)) !== ''
            && trim((string) $s->get(self::KEY_ID)) !== '' && Secret::open($s->get(self::PRIVATE_KEY)) !== '';
    }

    public static function redirectUri(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/members/apple/callback';
    }

    public static function authorizeUrl(string $state): string
    {
        return self::ISSUER.'/auth/authorize?'.http_build_query([
            'client_id' => trim((string) SettingsService::instance()->get(self::CLIENT_ID)),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'response_mode' => 'form_post',
            'scope' => 'name email',
            'state' => $state,
        ]);
    }

    /** @return array{sub:string,email:string} */
    public static function exchange(string $code): array
    {
        $clientId = trim((string) SettingsService::instance()->get(self::CLIENT_ID));
        $response = Http::asForm()->timeout(10)->post(self::ISSUER.'/auth/token', [
            'client_id' => $clientId,
            'client_secret' => self::clientSecret(),
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => self::redirectUri(),
        ]);
        $parts = explode('.', (string) $response->json('id_token', ''));
        if (! $response->successful() || count($parts) !== 3) {
            throw new RuntimeException('Apple kimlik jetonu vermedi.');
        }
        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true) ?: [];
        $verified = in_array($claims['email_verified'] ?? false, [true, 'true'], true);
        if (($claims['aud'] ?? '') !== $clientId || ($claims['iss'] ?? '') !== self::ISSUER || (int) ($claims['exp'] ?? 0) < time()
            || empty($claims['sub']) || empty($claims['email']) || ! $verified) {
            throw new RuntimeException('Apple kimlik jetonu geçersiz.');
        }

        return ['sub' => (string) $claims['sub'], 'email' => (string) $claims['email']];
    }

    /** İstemci sırrı: Team ID'nin özel anahtarıyla imzalı JWT (ES256, 5 dakika). */
    public static function clientSecret(): string
    {
        $s = SettingsService::instance();
        $b64 = static fn (string $v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $header = $b64((string) json_encode(['alg' => 'ES256', 'kid' => trim((string) $s->get(self::KEY_ID))]));
        $payload = $b64((string) json_encode([
            'iss' => trim((string) $s->get(self::TEAM_ID)), 'iat' => time(), 'exp' => time() + 300,
            'aud' => self::ISSUER, 'sub' => trim((string) $s->get(self::CLIENT_ID)),
        ]));
        $key = openssl_pkey_get_private(Secret::open($s->get(self::PRIVATE_KEY)));
        if ($key === false || ! openssl_sign($header.'.'.$payload, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Apple özel anahtarı okunamadı (.p8 dosyasının içeriğini yapıştırın).');
        }

        return $header.'.'.$payload.'.'.$b64(self::rawSignature($der));
    }

    /** OpenSSL'in DER (ASN.1) ECDSA imzası → JWT'nin istediği R||S (64 bayt). */
    public static function rawSignature(string $der): string
    {
        $offset = 2 + (ord($der[1]) & 0x80 ? ord($der[1]) & 0x7F : 0);
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $part = ltrim(substr($der, $offset + 2, $length), "\0");
            $out .= str_pad($part, 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $out;
    }
}
