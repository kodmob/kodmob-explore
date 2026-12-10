<?php

namespace Kodmob\GoogleLogin\Tests;

use App\Core\Settings\SettingsService;
use App\Core\Support\Secret;
use App\Modules\Account\ExternalLogin;
use App\Modules\Account\Registration;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Kodmob\GoogleLogin\GoogleLogin;
use Tests\TestCase;

/**
 * Google ile giriş paketi (6.0 aşama 3g1, K61): ayar yoksa yöntem görünmez; Google'ın kimlik jetonu denetlenir (kitle,
 * veren, doğrulanmış e-posta); akışın geri kalanı çekirdekte (Account\ExternalLogin, Tests\Feature\ExternalLoginTest).
 * Site üyeliği paketinin ayarları yükseltmede taşınır.
 */
class GoogleLoginTest extends TestCase
{
    private const ENV = 'blog,briefs,google-login';

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
    }

    private function configure(): void
    {
        $settings = SettingsService::instance();
        $settings->set(GoogleLogin::CLIENT_ID, 'istemci.apps.googleusercontent.com');
        $settings->set(GoogleLogin::CLIENT_SECRET, Secret::seal('sir'));
    }

    private function fakeGoogle(array $claims): void
    {
        $claims += ['iss' => 'https://accounts.google.com', 'aud' => 'istemci.apps.googleusercontent.com', 'email_verified' => true, 'exp' => time() + 600];
        $jwt = 'e30.'.rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=').'.imza';
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['id_token' => $jwt])]);
    }

    /** Google'a gidiş ve dönüş: dönüşün adresi. */
    private function roundTrip(): string
    {
        $start = $this->get('/v1/auth/google?locale=tr')->assertRedirect();
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', (string) $start->headers->get('Location'));
        $this->assertStringContainsString(urlencode('/api/v1/auth/google/callback'), (string) $start->headers->get('Location'));
        $state = (string) $start->getCookie(ExternalLogin::COOKIE, false)->getValue();
        $this->withUnencryptedCookie(ExternalLogin::COOKIE, $state);

        return (string) $this->get('/v1/auth/google/callback?state='.urlencode($state).'&code=kod')->assertRedirect()->headers->get('Location');
    }

    public function test_method_shows_only_when_configured(): void
    {
        $this->getJson('/v1/auth/methods')->assertOk()->assertJsonMissing(['key' => 'google']);
        $this->get('/v1/auth/google?locale=tr')->assertRedirectContains('ext_error=off');
        $this->configure();
        $this->getJson('/v1/auth/methods')->assertJsonFragment(['key' => 'google', 'kind' => 'redirect', 'url' => '/api/v1/auth/google', 'icon' => 'google']);
    }

    public function test_google_signs_up_a_verified_member(): void
    {
        $this->configure();
        SettingsService::instance()->set(Registration::SETTING, Registration::OPEN);
        $this->fakeGoogle(['sub' => 'g-123', 'email' => 'mehmet@ornek.test', 'name' => 'Mehmet Demir']);
        parse_str((string) parse_url($this->roundTrip(), PHP_URL_QUERY), $query);
        $this->postJson('/v1/auth/external', ['token' => $query['ext']])->assertOk()->assertJsonPath('method', 'google');
        $user = User::query()->where('email', 'mehmet@ornek.test')->firstOrFail();
        $this->assertSame('Mehmet Demir', (string) $user->display_name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame('g-123', DB::table('user_identities')->where('user_id', $user->id)->where('method', 'google')->value('subject'));
    }

    public function test_unverified_or_foreign_tokens_are_refused(): void
    {
        $this->configure();
        SettingsService::instance()->set(Registration::SETTING, Registration::OPEN);
        $this->fakeGoogle(['sub' => 'g-1', 'email' => 'a@ornek.test', 'email_verified' => false]);
        $this->assertStringContainsString('ext_error=failed', $this->roundTrip());
        $this->fakeGoogle(['sub' => 'g-2', 'email' => 'b@ornek.test', 'aud' => 'baska-istemci']);
        $this->assertStringContainsString('ext_error=failed', $this->roundTrip());
        $this->assertSame(0, User::query()->count());
    }

    public function test_members_settings_are_copied_on_upgrade(): void
    {
        DB::table('settings')->insert([
            ['setting_key' => 'members.google_client_id', 'scope' => 'global', 'value' => 'eski.apps.googleusercontent.com', 'updated_at' => now()],
            ['setting_key' => 'members.google_client_secret', 'scope' => 'global', 'value' => Secret::seal('eski-sir'), 'updated_at' => now()],
        ]);
        (require dirname(__DIR__).'/database/migrations/2026_12_10_000200_copy_google_settings_from_members.php')->up();
        SettingsService::instance()->flush();
        $this->assertSame('eski.apps.googleusercontent.com', (string) SettingsService::instance()->get(GoogleLogin::CLIENT_ID));
        $this->assertSame('eski-sir', Secret::open(SettingsService::instance()->get(GoogleLogin::CLIENT_SECRET)));
        $this->assertTrue(GoogleLogin::enabled());
    }
}
