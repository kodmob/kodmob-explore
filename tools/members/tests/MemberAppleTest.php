<?php

namespace Kodmob\Members\Tests;

use App\Core\Settings\SettingsService;
use App\Core\Support\Secret;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Kodmob\Members\AppleLogin;
use Tests\TestCase;

/**
 * Apple ile giriş ve bağlı hesaplar (Faz 3.3, AppleLogin, Members::link / unlink): istemci sırrı ES256 ile imzalı,
 * dönüş POST ile, state çerezle eşleşir; oturumdaki hesaba bağlama; son giriş yöntemi kaldırılamaz.
 */
class MemberAppleTest extends TestCase
{
    private const ENV = 'blog,briefs,members';

    private string $public = '';

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
        $this->withCredentials();
        // Yalnızca teste ait, atılabilir P-256 anahtarı (Windows'ta openssl_pkey_new yapılandırma dosyası ister).
        $pem = (string) file_get_contents(base_path('tests/fixtures/apple/test-key.p8'));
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

    /** Apple'ın verdiği kimlik jetonunun içeriği (sahte belirteç ucu her istekte buradan okur). */
    private array $claims = [];

    private function fakeApple(string $sub, string $email): void
    {
        $this->claims = ['iss' => 'https://appleid.apple.com', 'aud' => 'com.ornek.giris', 'sub' => $sub, 'email' => $email, 'email_verified' => 'true', 'exp' => time() + 600];
        Http::fake(['appleid.apple.com/auth/token' => fn () => Http::response(['id_token' => 'e30.'.rtrim(strtr(base64_encode((string) json_encode($this->claims)), '+/', '-_'), '=').'.imza'])]);
    }

    /** @return array{0:string,1:TestResponse} state ve başlangıç yanıtı */
    private function start(string $query = ''): array
    {
        $res = $this->get('/v1/members/apple?locale=tr'.$query)->assertRedirect();
        $cookie = $res->getCookie(AppleLogin::STATE_COOKIE, false);
        $this->assertSame('none', strtolower((string) $cookie->getSameSite()), 'Apple POST ile döner');
        $this->assertTrue($cookie->isSecure());

        return [(string) $cookie->getValue(), $res];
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

    public function test_login_link_and_unlink(): void
    {
        $this->getJson('/v1/members/me')->assertJsonPath('apple', true);
        [$state, $start] = $this->start();
        $this->assertStringStartsWith('https://appleid.apple.com/auth/authorize?', (string) $start->headers->get('Location'));
        $this->assertStringContainsString('response_mode=form_post', (string) $start->headers->get('Location'));

        // Yanlış state: giriş yok; doğru state: üye olur (ad yalnızca ilk girişte formla gelir).
        $this->fakeApple('a-001', 'gizli@privaterelay.appleid.com');
        $this->withUnencryptedCookie(AppleLogin::STATE_COOKIE, $state);
        $this->post('/v1/members/apple/callback', ['state' => 'baska', 'code' => 'kod'])->assertRedirectContains('apple=hata');
        $done = $this->post('/v1/members/apple/callback', ['state' => $state, 'code' => 'kod', 'user' => json_encode(['name' => ['firstName' => 'Zeynep', 'lastName' => 'Kaya']])])->assertRedirect();
        $this->assertStringNotContainsString('apple=hata', (string) $done->headers->get('Location'));
        $member = DB::table('members')->where('apple_id', 'a-001')->first();
        $this->assertSame(['Zeynep Kaya', 'zeynep-kaya', null], [$member->name, $member->username, $member->password]);

        // Son giriş yöntemi kaldırılamaz.
        $this->withUnencryptedCookie('km_member', (string) $done->getCookie('km_member', false)->getValue());
        $this->postJson('/v1/members/unlink', ['provider' => 'apple'])->assertStatus(422)->assertJsonPath('code', 'km_member_last_login');
        $this->postJson('/v1/members/unlink', ['provider' => 'facebook'])->assertStatus(422);

        // Oturumdaki hesaba Google bağlanmış gibi: Apple kaldırılabilir; sonra Apple yeniden bağlanır (link kipi).
        DB::table('members')->where('id', $member->id)->update(['google_id' => 'g-9']);
        $this->postJson('/v1/members/unlink', ['provider' => 'apple'])->assertOk()->assertJsonPath('member.apple', false)->assertJsonPath('member.google', true);
        [$linkState] = $this->start('&link=1');
        $this->assertStringEndsWith('.link', $linkState);
        $this->withUnencryptedCookie(AppleLogin::STATE_COOKIE, $linkState);
        $this->fakeApple('a-002', 'baska@ornek.test');
        $this->post('/v1/members/apple/callback', ['state' => $linkState, 'code' => 'kod'])->assertRedirectContains('apple=baglandi');
        $this->assertSame('a-002', DB::table('members')->where('id', $member->id)->value('apple_id'));
        $this->assertSame(1, DB::table('members')->count(), 'bağlama yeni üye açmaz');

        // Başka üyenin Apple hesabı bağlanamaz.
        $other = DB::table('members')->insertGetId(['name' => 'Ali', 'email' => 'ali@ornek.test', 'username' => 'ali', 'apple_id' => 'a-003', 'status' => 'active', 'locale' => 'tr', 'created_at' => now(), 'updated_at' => now()]);
        [$linkState] = $this->start('&link=1');
        $this->withUnencryptedCookie(AppleLogin::STATE_COOKIE, $linkState);
        $this->fakeApple('a-003', 'ali@ornek.test');
        $this->post('/v1/members/apple/callback', ['state' => $linkState, 'code' => 'kod'])->assertRedirectContains('apple=baska');
        $this->assertSame('a-003', DB::table('members')->where('id', $other)->value('apple_id'));
    }
}
