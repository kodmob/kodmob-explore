<?php

namespace Kodmob\Members\Tests;

use App\Core\Exceptions\ValidationException;
use App\Core\Settings\SettingsService;
use App\Core\Sms\LogGateway;
use App\Core\Sms\SmsGateway;
use App\Core\Sms\SmsProvider;
use App\Core\Sms\SmsProviders;
use App\Core\Sms\SmsSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Kodmob\Members\MemberPhone;
use Kodmob\Members\Members;
use Kodmob\Members\Organizations;
use Tests\TestCase;

/**
 * Telefonla doğrulama ve SMS ile şifre yenileme (Faz 3.3, Modules\Members\MemberPhone): kod SMS ile, özeti saklanır;
 * deneme sınırı; doğrulanmış telefonla giriş; numara kayıtlı mı söylenmez.
 */
class MemberPhoneTest extends TestCase
{
    private const ENV = 'blog,briefs,members,sms';

    /** @var list<array{numbers:list<string>,text:string}> */
    public static array $sent = [];

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
        $this->withCredentials();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response("0000000000000000000000000000000000A:1\n", 200)]);
        Mail::fake();
        self::$sent = [];
        SmsProviders::register(new class implements SmsProvider
        {
            public function key(): string
            {
                return 'yakala';
            }

            public function label(): string
            {
                return 'Test';
            }

            public function help(): string
            {
                return '';
            }

            public function fields(): array
            {
                return [];
            }

            public function gateway(array $values): SmsGateway
            {
                return new class implements SmsGateway
                {
                    public function send(array $numbers, string $text, string $encoding): string
                    {
                        MemberPhoneTest::$sent[] = ['numbers' => $numbers, 'text' => $text];

                        return 'test';
                    }

                    public function senders(): array
                    {
                        return ['TEST'];
                    }
                };
            }
        });
        SmsSettings::save(['provider' => 'yakala', 'values' => []]);
    }

    protected function tearDown(): void
    {
        // Sahte sağlayıcı süreçte kalmasın (SmsTest sağlayıcı listesini denetler).
        SmsProviders::reset();
        parent::tearDown();
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
    }

    private function lastCode(): string
    {
        preg_match('/\b(\d{6})\b/', (string) end(self::$sent)['text'], $m);

        return $m[1] ?? '';
    }

    public function test_phone_is_verified_by_code_then_used_to_log_in_and_reset(): void
    {
        $res = $this->postJson('/v1/members/register', [
            'name' => 'Ayşe Yılmaz', 'email' => 'ayse@ornek.test', 'password' => 'Guclu-sifre-2026', 'consent' => true, 'website' => '',
            'started_at' => (int) (microtime(true) * 1000) - 10000, 'locale' => 'tr',
        ])->assertOk();
        $this->withUnencryptedCookie('km_member', (string) $res->getCookie('km_member', false)?->getValue());

        $this->postJson('/v1/members/phone/code')->assertStatus(422)->assertJsonStructure(['details' => ['fields' => ['phone']]]);
        $this->putJson('/v1/members/me', ['phone' => '0532 111 22 33'])->assertOk()
            ->assertJsonPath('profile.phone_verified', false)->assertJsonPath('profile.sms', true);
        $this->postJson('/v1/members/phone/code')->assertOk()->assertJsonPath('minutes', 10);
        $this->assertSame(['5321112233'], self::$sent[0]['numbers']);
        $code = $this->lastCode();
        $this->assertSame(6, strlen($code));
        $this->assertFalse(DB::table('member_tokens')->where('token_hash', 'like', '%'.$code.'%')->exists(), 'kod düz saklanmaz');

        // Yanlış kod; doğru kod doğrular.
        $this->postJson('/v1/members/phone/verify', ['code' => $code === '000000' ? '111111' : '000000'])->assertStatus(422)->assertJsonPath('details.fields.code', 'Kod hatalı ya da süresi dolmuş.');
        $this->postJson('/v1/members/phone/verify', ['code' => $code])->assertOk()->assertJsonPath('profile.phone_verified', true);
        $this->postJson('/v1/members/phone/code')->assertStatus(422);

        // Numara değişince doğrulama düşer; eskisine dönülse de yeniden doğrulanır.
        $this->putJson('/v1/members/me', ['phone' => '+90 532 999 88 77'])->assertOk()->assertJsonPath('profile.phone_verified', false);
        $this->postJson('/v1/members/phone/code')->assertOk();
        $this->postJson('/v1/members/phone/verify', ['code' => $this->lastCode()])->assertOk();

        // Doğrulanmış telefonla giriş.
        $this->postJson('/v1/members/logout')->assertOk();
        $this->postJson('/v1/members/login', ['email' => '0532 999 88 77', 'password' => 'Guclu-sifre-2026'])->assertOk()->assertJsonPath('member.email', 'ayse@ornek.test');
        $this->postJson('/v1/members/login', ['email' => '0532 111 22 33', 'password' => 'Guclu-sifre-2026'])->assertStatus(422);

        // SMS ile şifre yenileme: kayıtsız numara için de aynı yanıt (SMS gitmez).
        $count = count(self::$sent);
        $this->postJson('/v1/members/forgot/sms', ['phone' => '0555 000 00 00'])->assertOk();
        $this->assertCount($count, self::$sent);
        $this->postJson('/v1/members/forgot/sms', ['phone' => '05329998877'])->assertOk();
        $this->assertCount($count + 1, self::$sent);
        $this->postJson('/v1/members/reset/sms', ['phone' => '05329998877', 'code' => $this->lastCode(), 'password' => 'Yeni-sifre-2026x'])->assertOk()
            ->assertCookie('km_member', null, false);
        $this->postJson('/v1/members/login', ['email' => 'ayse@ornek.test', 'password' => 'Yeni-sifre-2026x'])->assertOk();
    }

    private function phoneSignupOn(): void
    {
        SettingsService::instance()->set(MemberPhone::SIGNUP, true);
    }

    private function enter(array $body): TestResponse
    {
        $this->flushHeaders();

        return $this->postJson('/v1/members/phone/enter', $body);
    }

    public function test_phone_signup_is_on_by_default_while_sms_works(): void
    {
        $this->getJson('/v1/members/me')->assertOk()->assertJsonPath('phone_signup', true)->assertJsonPath('sms', true);

        // SMS kapalıysa telefonla üyelik görünmez (ziyaretçi e-posta ve şifreyle devam eder).
        SmsSettings::save(['provider' => 'off']);
        $this->getJson('/v1/members/me')->assertOk()->assertJsonPath('phone_signup', false)->assertJsonPath('sms', false);
        $this->postJson('/v1/members/phone/start', ['phone' => '0532 444 55 66'])->assertStatus(409);

        // Ayar kapatılınca da.
        SmsSettings::save(['provider' => 'yakala']);
        SettingsService::instance()->set(MemberPhone::SIGNUP, false);
        $this->getJson('/v1/members/me')->assertOk()->assertJsonPath('phone_signup', false);
        $this->postJson('/v1/members/phone/start', ['phone' => '0532 444 55 66'])->assertStatus(409)->assertJsonPath('code', 'km_member_phone_off');
        $this->postJson('/v1/members/phone/enter', ['phone' => '0532 444 55 66', 'code' => '123456'])->assertStatus(409);
        $this->assertSame([], self::$sent);
    }

    public function test_a_code_asked_again_goes_through_the_fallback_provider(): void
    {
        SmsProviders::register(new class implements SmsProvider
        {
            public function key(): string
            {
                return 'yedek';
            }

            public function label(): string
            {
                return 'Yedek';
            }

            public function help(): string
            {
                return '';
            }

            public function fields(): array
            {
                return [];
            }

            public function gateway(array $values): SmsGateway
            {
                return new LogGateway('YEDEK');
            }
        });
        SmsSettings::save(['provider' => 'yakala', 'fallback' => 'yedek']);
        // İlk kod birincilden; kodun süresi içinde yeniden istenince yedekten (birincil kabul edip göndermemiş olabilir).
        $this->postJson('/v1/members/phone/start', ['phone' => '0532 444 55 66'])->assertOk();
        $this->postJson('/v1/members/phone/start', ['phone' => '0532 444 55 66'])->assertOk();
        // Başka numara: yeniden istek değil.
        $this->postJson('/v1/members/phone/start', ['phone' => '0532 444 55 77'])->assertOk();
        $this->assertSame(['yakala', 'yedek', 'yakala'], DB::table('sms_log')->orderBy('id')->pluck('provider')->all());
        $this->assertCount(2, self::$sent, 'yedeğin gönderdiği birincilde görünmez');
    }

    public function test_member_without_email_signs_up_and_logs_in_by_phone(): void
    {
        $this->phoneSignupOn();
        // Kayıtlı olan ve olmayan numara aynı yanıtı alır.
        $this->postJson('/v1/members/phone/start', ['phone' => '0532 444 55 66'])->assertOk()->assertExactJson(['ok' => true, 'minutes' => 10]);
        $this->assertSame(['5324445566'], self::$sent[0]['numbers']);
        $code = $this->lastCode();

        // Yeni numara: ad ve onay istenir, kod harcanmaz.
        $this->enter(['phone' => '+905324445566', 'code' => $code])->assertStatus(422)
            ->assertJsonStructure(['details' => ['fields' => ['name', 'consent']]]);
        $res = $this->enter(['phone' => '05324445566', 'code' => $code, 'name' => 'Zeynep Ak', 'consent' => true])->assertOk()
            ->assertJsonPath('member.name', 'Zeynep Ak')->assertJsonPath('member.email', '')->assertJsonPath('member.has_password', false)
            ->assertCookie('km_member', null, false);
        $row = DB::table('members')->where('phone', '+905324445566')->first();
        $this->assertNull($row->email, 'e-postasız üye');
        $this->assertNotNull($row->phone_verified_at);
        Mail::assertNothingSent();
        $this->enter(['phone' => '05324445566', 'code' => $code])->assertStatus(422)->assertJsonPath('details.fields.code', 'Kod hatalı ya da süresi dolmuş.');

        // Oturumdan: şifresi yokken "şu anki" istenmeden şifre belirlenir; numara giriş kimliği, değiştirilemez.
        $this->withUnencryptedCookie('km_member', (string) $res->getCookie('km_member', false)?->getValue());
        $this->postJson('/v1/members/password', ['password' => 'Guclu-sifre-2026'])->assertOk();
        $this->putJson('/v1/members/me', ['phone' => '+90 532 000 11 22'])->assertStatus(422)->assertJsonPath('details.fields.phone', 'Telefon numarası giriş kimliğiniz; bu hesapta değiştirilemez.');
        $this->putJson('/v1/members/me', ['phone' => ''])->assertStatus(422);
        $this->postJson('/v1/members/logout')->assertOk();

        // Kayıtlı numara: kodla doğrudan girer (ad sorulmaz); şifreyle de.
        $this->flushHeaders();
        $this->postJson('/v1/members/phone/start', ['phone' => '0532 444 55 66'])->assertOk()->assertExactJson(['ok' => true, 'minutes' => 10]);
        $this->enter(['phone' => '05324445566', 'code' => $this->lastCode()])->assertOk()->assertJsonPath('member.name', 'Zeynep Ak');
        $this->flushHeaders();
        $this->postJson('/v1/members/login', ['phone' => '0532 444 55 66', 'password' => 'Guclu-sifre-2026'])->assertOk()->assertJsonPath('member.name', 'Zeynep Ak');
        $this->assertSame(1, DB::table('members')->count());
    }

    public function test_phone_signup_with_optional_email_and_password(): void
    {
        $this->phoneSignupOn();
        $this->postJson('/v1/members/phone/start', ['phone' => '0532 777 88 99'])->assertOk();
        $code = $this->lastCode();
        $this->enter(['phone' => '05327778899', 'code' => $code, 'name' => 'Can', 'consent' => true, 'email' => 'yanlis', 'password' => 'kisa'])
            ->assertStatus(422)->assertJsonStructure(['details' => ['fields' => ['email']]]);
        $this->enter(['phone' => '05327778899', 'code' => $code, 'name' => 'Can Er', 'consent' => true, 'email' => 'Can@Ornek.test', 'password' => 'Guclu-sifre-2026'])
            ->assertOk()->assertJsonPath('member.email', 'can@ornek.test')->assertJsonPath('member.verified', false)->assertJsonPath('member.has_password', true);
        // E-posta verildiyse doğrulama e-postası gider.
        Mail::assertSentCount(1);
    }

    public function test_unverified_number_on_another_account_moves_to_the_proven_owner(): void
    {
        $res = $this->postJson('/v1/members/register', [
            'name' => 'Ayşe Yılmaz', 'email' => 'ayse@ornek.test', 'password' => 'Guclu-sifre-2026', 'consent' => true, 'website' => '',
            'started_at' => (int) (microtime(true) * 1000) - 10000,
        ])->assertOk();
        $this->withUnencryptedCookie('km_member', (string) $res->getCookie('km_member', false)?->getValue());
        $this->putJson('/v1/members/me', ['phone' => '0532 555 66 77'])->assertOk();
        $this->postJson('/v1/members/logout')->assertOk();

        $this->phoneSignupOn();
        $this->flushHeaders();
        $this->postJson('/v1/members/phone/start', ['phone' => '05325556677'])->assertOk();
        $this->enter(['phone' => '05325556677', 'code' => $this->lastCode(), 'name' => 'Numaranın Sahibi', 'consent' => true])->assertOk()
            ->assertJsonPath('member.name', 'Numaranın Sahibi');
        $this->assertNull(DB::table('members')->where('email', 'ayse@ornek.test')->value('phone'), 'doğrulanmamış numara düştü');
        $this->assertSame(2, DB::table('members')->count());
    }

    public function test_codes_are_per_number_and_wrong_tries_are_limited(): void
    {
        $this->phoneSignupOn();
        $this->postJson('/v1/members/phone/start', ['phone' => '05321110000'])->assertOk();
        $first = $this->lastCode();
        $this->postJson('/v1/members/phone/start', ['phone' => '05322220000'])->assertOk();
        $second = $this->lastCode();
        // Başka numaranın kodu geçmez; numara başına beş yanlıştan sonra doğru kod da geçmez, öteki numara etkilenmez.
        $this->enter(['phone' => '05321110000', 'code' => $second === $first ? '000000' : $second])->assertStatus(422);
        $wrong = $first === '123456' ? '654321' : '123456';
        for ($i = 0; $i < 4; $i++) {
            $this->enter(['phone' => '05321110000', 'code' => $wrong])->assertStatus(422);
        }
        $this->enter(['phone' => '05321110000', 'code' => $first, 'name' => 'Bir', 'consent' => true])->assertStatus(422)->assertJsonStructure(['details' => ['fields' => ['code']]]);
        $this->enter(['phone' => '05322220000', 'code' => $second, 'name' => 'İki', 'consent' => true])->assertOk();
        // Numara başına saatte üç kod (öteki numaralar bunu doldurmaz: sınır sitenin değil numaranın).
        $this->postJson('/v1/members/phone/start', ['phone' => '05323330000'])->assertOk();
        $this->postJson('/v1/members/phone/start', ['phone' => '05323330000'])->assertOk();
        $this->postJson('/v1/members/phone/start', ['phone' => '05323330000'])->assertOk();
        $this->postJson('/v1/members/phone/start', ['phone' => '05323330000'])->assertStatus(429);
    }

    public function test_by_phone_finds_or_creates_for_package_login(): void
    {
        $this->assertNull(Members::byPhone('0532 123 45 67'));
        $created = Members::byPhone('0532 123 45 67', ['name' => 'Daire 12 Sakini'], create: true);
        $this->assertSame('', $created['email']);
        $this->assertSame('+905321234567', $created['phone']);
        $this->assertTrue($created['phone_verified']);
        $this->assertSame($created['id'], Members::byPhone('+90 532 123 45 67', ['name' => 'Başka'], create: true)['id'], 'aynı numara aynı üye');

        // Günlük temizlik (members:prune) doğrulanmamış eski kayıtları siler; telefonu doğrulanmış e-postasız üyeyi değil.
        DB::table('members')->where('id', $created['id'])->update(['last_login_at' => null, 'created_at' => now()->subDays(60)->format('Y-m-d H:i:s')]);
        collect(app(Schedule::class)->events())->first(static fn ($e) => $e->description === 'members:prune')->run(app());
        $this->assertTrue(DB::table('members')->where('id', $created['id'])->exists());
        $this->expectException(ValidationException::class);
        Members::byPhone('0532 999 00 00', [], create: true);
    }

    public function test_organization_invites_by_phone(): void
    {
        SettingsService::instance()->set(Organizations::SETTING, 'admins');
        $org = Organizations::create('Çınar Sitesi');
        Organizations::invite($org['id'], '0532 666 77 88', Organizations::MEMBER, 'B-7');
        $this->assertStringContainsString('Çınar Sitesi', (string) end(self::$sent)['text'], 'SMS ile davet');
        $this->assertSame('+905326667788', Organizations::invites($org['id'])[0]['contact']);
        $this->assertSame('', Organizations::invites($org['id'])[0]['email']);

        // Numarayı doğrulayarak giren kişi daveti Kurumlarım'da görür ve kabul eder.
        $this->phoneSignupOn();
        $this->postJson('/v1/members/phone/start', ['phone' => '05326667788'])->assertOk();
        $res = $this->enter(['phone' => '05326667788', 'code' => $this->lastCode(), 'name' => 'Selin Ay', 'consent' => true])->assertOk();
        $this->withUnencryptedCookie('km_member', (string) $res->getCookie('km_member', false)?->getValue());
        $invite = (int) $this->getJson('/v1/members/orgs')->assertOk()->assertJsonPath('invites.0.org', 'Çınar Sitesi')->json('invites.0.id');
        $this->postJson('/v1/members/orgs/accept', ['invite' => $invite])->assertOk();
        $this->getJson('/v1/members/orgs')->assertOk()->assertJsonPath('orgs.0.name', 'Çınar Sitesi')->assertJsonCount(0, 'invites');
        $this->assertSame([], Organizations::invites($org['id']));

        // Başka numaraya gelen davet bu üyeye görünmez, kabul de edilemez.
        Organizations::invite($org['id'], '+90 532 000 99 99', Organizations::MEMBER);
        $other = (int) DB::table('member_org_invites')->where('phone', '+905320009999')->value('id');
        $this->getJson('/v1/members/orgs')->assertOk()->assertJsonCount(0, 'invites');
        $this->postJson('/v1/members/orgs/accept', ['invite' => $other])->assertForbidden()->assertJsonPath('code', 'km_org_invite_phone');
        $this->postJson('/v1/members/orgs/decline', ['invite' => $other])->assertOk();
        $this->assertTrue(DB::table('member_org_invites')->where('id', $other)->exists(), 'başkasının davetini reddedemez');
        // Geçersiz iletişim.
        $this->expectException(ValidationException::class);
        Organizations::invite($org['id'], 'ne e-posta ne telefon', Organizations::MEMBER);
    }

    public function test_wrong_codes_burn_the_code_and_sends_are_limited(): void
    {
        $res = $this->postJson('/v1/members/register', [
            'name' => 'Mehmet', 'email' => 'mehmet@ornek.test', 'password' => 'Guclu-sifre-2026', 'consent' => true, 'website' => '',
            'started_at' => (int) (microtime(true) * 1000) - 10000, 'locale' => 'en',
        ])->assertOk();
        $this->withUnencryptedCookie('km_member', (string) $res->getCookie('km_member', false)?->getValue());
        $this->putJson('/v1/members/me', ['phone' => '+44 7700 900123'])->assertOk();
        $this->postJson('/v1/members/phone/code')->assertOk();
        $this->assertStringContainsString('verification code', (string) end(self::$sent)['text'], 'üyenin dilinde');
        $code = $this->lastCode();
        $wrong = $code === '123456' ? '654321' : '123456';
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/members/phone/verify', ['code' => $wrong])->assertStatus(422);
        }
        $this->postJson('/v1/members/phone/verify', ['code' => $code])->assertStatus(422);
        $this->assertSame(0, DB::table('member_tokens')->where('purpose', 'phone')->count(), 'beş yanlıştan sonra kod silinir');

        // Saatte üç kod.
        $this->postJson('/v1/members/phone/code')->assertOk();
        $this->postJson('/v1/members/phone/code')->assertOk();
        $this->postJson('/v1/members/phone/code')->assertStatus(429)->assertJsonPath('code', 'km_member_sms_rate');
    }
}
