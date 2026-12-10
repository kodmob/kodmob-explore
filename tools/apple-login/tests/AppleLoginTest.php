<?php

namespace Kodmob\AppleLogin\Tests;

use App\Core\Settings\SettingsService;
use App\Core\Support\Secret;
use App\Modules\Account\ExternalLogin;
use App\Modules\Account\Registration;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Kodmob\AppleLogin\AppleLogin;
use Tests\TestCase;

/**
 * Apple ile giriş paketi (6.0 aşama 3g1, K61): istemci sırrı ES256 ile imzalı, dönüş POST ile, durum çerezi
 * SameSite=None; ad yalnızca ilk girişte formla gelir. Akışın geri kalanı çekirdekte (Account\ExternalLogin).
 */
class AppleLoginTest extends TestCase
{
    private const ENV = 'blog,briefs,apple-login';

    private string $public = '';

    private array $claims = [];

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
        Mail::fake();
        // Yalnızca teste ait, atılabilir P-256 anahtarı (Windows'ta openssl_pkey_new yapılandırma dosyası ister).
        $pem = (string) file_get_contents(__DIR__.'/fixtures/test-key.p8');
        $this->public = (string) openssl_pkey_get_details(openssl_pkey_get_private($pem))['key'];
        $s = SettingsService::instance();
        $s->set(AppleLogin::CLIENT_ID, 'com.ornek.giris');
        $s->set(AppleLogin::TEAM_ID, 'TEAM123456');
        $s->set(AppleLogin::KEY_ID, 'KEY1234567');
        $s->set(AppleLogin::PRIVATE_KEY, Secret::seal($pem));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
    }

    private function fakeApple(string $sub, string $email): void
    {
        $this->claims = ['iss' => 'https://appleid.apple.com', 'aud' => 'com.ornek.giris', 'sub' => $sub, 'email' => $email, 'email_verified' => 'true', 'exp' => time() + 600];
        Http::fake(['appleid.apple.com/auth/token' => fn () => Http::response(['id_token' => 'e30.'.rtrim(strtr(base64_encode((string) json_encode($this->claims)), '+/', '-_'), '=').'.imza'])]);
    }

    public function test_client_secret_is_a_valid_es256_jwt(): void
    {
        [$header, $payload, $signature] = explode('.', AppleLogin::clientSecret());
        $decode = static fn (string $v) => base64_decode(strtr($v, '-_', '+/'));
        $this->assertSame(['alg' => 'ES256', 'kid' => 'KEY1234567'], json_decode($decode($header), true));
        $claims = json_decode($decode($payload), true);
        $this->assertSame(['TEAM123456', 'https://appleid.apple.com', 'com.ornek.giris'], [$claims['iss'], $claims['aud'], $claims['sub']]);
        $raw = $decode($signature);
        $this->assertSame(64, strlen($raw));
        // R||S → DER: imza açık anahtarla doğrulanır.
        $int = static function (string $part) {
            $part = ltrim($part, "\0");
            $part = ord($part[0]) > 0x7F ? "\0".$part : $part;

            return "\x02".chr(strlen($part)).$part;
        };
        $body = $int(substr($raw, 0, 32)).$int(substr($raw, 32));
        $this->assertSame(1, openssl_verify($header.'.'.$payload, "\x30".chr(strlen($body)).$body, $this->public, OPENSSL_ALGO_SHA256));
    }

    public function test_apple_signs_up_with_the_first_login_name(): void
    {
        SettingsService::instance()->set(Registration::SETTING, Registration::OPEN);
        $this->getJson('/v1/auth/methods')->assertJsonFragment(['key' => 'apple', 'kind' => 'redirect', 'url' => '/api/v1/auth/apple']);
        $start = $this->get('/v1/auth/apple?locale=tr')->assertRedirect();
        $this->assertStringStartsWith('https://appleid.apple.com/auth/authorize?', (string) $start->headers->get('Location'));
        $this->assertStringContainsString('response_mode=form_post', (string) $start->headers->get('Location'));
        $cookie = $start->getCookie(ExternalLogin::COOKIE, false);
        $this->assertSame('none', strtolower((string) $cookie->getSameSite()), 'Apple POST ile döner');
        $this->assertTrue($cookie->isSecure());

        $this->fakeApple('a-001', 'gizli@privaterelay.appleid.com');
        $this->withUnencryptedCookie(ExternalLogin::COOKIE, (string) $cookie->getValue());
        $done = $this->post('/v1/auth/apple/callback', ['state' => (string) $cookie->getValue(), 'code' => 'kod', 'user' => json_encode(['name' => ['firstName' => 'Zeynep', 'lastName' => 'Kaya']])])->assertRedirect();
        parse_str((string) parse_url((string) $done->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->postJson('/v1/auth/external', ['token' => $query['ext'] ?? ''])->assertOk()->assertJsonPath('method', 'apple');
        $user = User::query()->where('email', 'gizli@privaterelay.appleid.com')->firstOrFail();
        $this->assertSame(['Zeynep Kaya', 'zeynep-kaya'], [(string) $user->display_name, (string) $user->username]);
        $this->assertSame('a-001', DB::table('user_identities')->where('method', 'apple')->value('subject'));
    }

    public function test_members_settings_are_copied_on_upgrade(): void
    {
        DB::table('settings')->where('setting_key', 'like', 'apple.%')->delete();
        foreach (['client_id' => 'com.eski.giris', 'team_id' => 'TEAM000000', 'key_id' => 'KEY0000000', 'private_key' => Secret::seal('pem')] as $key => $value) {
            DB::table('settings')->insert(['setting_key' => 'members.apple_'.$key, 'scope' => 'global', 'value' => $value, 'updated_at' => now()]);
        }
        (require dirname(__DIR__).'/database/migrations/2026_12_10_000300_copy_apple_settings_from_members.php')->up();
        SettingsService::instance()->flush();
        $this->assertSame(['com.eski.giris', 'TEAM000000', 'KEY0000000', 'pem'], [
            (string) SettingsService::instance()->get(AppleLogin::CLIENT_ID), (string) SettingsService::instance()->get(AppleLogin::TEAM_ID),
            (string) SettingsService::instance()->get(AppleLogin::KEY_ID), Secret::open(SettingsService::instance()->get(AppleLogin::PRIVATE_KEY)),
        ]);
    }
}
