<?php

namespace Kodmob\SmsLogin\Tests;

use App\Core\Security\Roles;
use App\Core\Settings\SettingsService;
use App\Core\Sms\SmsGateway;
use App\Core\Sms\SmsProvider;
use App\Core\Sms\SmsProviders;
use App\Core\Sms\SmsSettings;
use App\Core\Support\Clock;
use App\Modules\Account\Registration;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * SMS ile giriş paketi (6.0 aşama 3g1, K61): kod numaraya bağlı, yanıt numaradan bağımsız; hesabı olan numarada giriş,
 * olmayanda kayıt ayarına göre ad ve onayla hesap; yanlış denemeler sınırlı; SMS yoksa yöntem görünmez.
 */
class SmsLoginTest extends TestCase
{
    private const ENV = 'blog,briefs,sms,sms-login';

    /** @var list<array{numbers:list<string>,text:string}> */
    public static array $sent = [];

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
        Mail::fake();
        self::$sent = [];
    }

    protected function tearDown(): void
    {
        SmsProviders::reset();
        parent::tearDown();
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
    }

    private function sms(): void
    {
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
                        SmsLoginTest::$sent[] = ['numbers' => $numbers, 'text' => $text];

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

    private function code(): string
    {
        preg_match('/(\d{6})/', (string) (end(self::$sent)['text'] ?? ''), $m);

        return $m[1] ?? '';
    }

    public function test_method_needs_an_sms_provider(): void
    {
        $this->getJson('/v1/auth/methods')->assertJsonMissing(['key' => 'sms']);
        $this->postJson('/v1/auth/sms/start', ['phone' => '+90 532 111 22 33'])->assertStatus(409)->assertJsonPath('code', 'km_sms_login_off');
        $this->sms();
        $this->getJson('/v1/auth/methods')->assertJsonFragment(['key' => 'sms', 'kind' => 'code', 'url' => '/api/v1/auth/sms']);
    }

    public function test_verified_phone_signs_in_and_wrong_codes_are_limited(): void
    {
        $this->sms();
        $this->as(Roles::MEMBER, 'ayse');
        User::query()->where('username', 'ayse')->update(['phone' => '+905321112233', 'phone_verified_at' => Clock::now(), 'email_verified_at' => Clock::now()]);

        $this->postJson('/v1/auth/sms/start', ['phone' => '12'])->assertStatus(422);
        $this->postJson('/v1/auth/sms/start', ['phone' => '+90 532 111 22 33'])->assertOk()->assertJsonPath('sent', true);
        $this->assertCount(1, self::$sent);
        $code = $this->code();
        $this->postJson('/v1/auth/sms/enter', ['phone' => '+905321112233', 'code' => '000000'])->assertStatus(422);
        $this->postJson('/v1/auth/sms/enter', ['phone' => '+905321112233', 'code' => $code])->assertOk()
            ->assertJsonPath('method', 'sms')->assertJsonPath('next', 'app');
        // Kod tek kullanımlık.
        $this->postJson('/v1/auth/sms/enter', ['phone' => '+905321112233', 'code' => $code])->assertStatus(422);

        // Beş yanlış denemede kod düşer.
        $this->postJson('/v1/auth/sms/start', ['phone' => '+905321112233'])->assertOk();
        $code = $this->code();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/auth/sms/enter', ['phone' => '+905321112233', 'code' => '11111'.$i])->assertStatus(422);
        }
        $this->postJson('/v1/auth/sms/enter', ['phone' => '+905321112233', 'code' => $code])->assertStatus(422);
    }

    public function test_unknown_number_signs_up_by_the_registration_setting(): void
    {
        $this->sms();
        // Yanıt numaradan bağımsız: kayıtlı olmayan numaraya da kod gider.
        $this->postJson('/v1/auth/sms/start', ['phone' => '+905339998877'])->assertOk()->assertJsonPath('sent', true);
        $this->postJson('/v1/auth/sms/enter', ['phone' => '+905339998877', 'code' => $this->code()])->assertStatus(403)->assertJsonPath('code', 'km_registration_closed');

        SettingsService::instance()->set(Registration::SETTING, Registration::OPEN);
        $this->postJson('/v1/auth/sms/start', ['phone' => '+905339998877'])->assertOk();
        $code = $this->code();
        // Ad ve onay yoksa kod harcanmaz; sonra hesap açılır, telefon doğrulanmış.
        $this->postJson('/v1/auth/sms/enter', ['phone' => '+905339998877', 'code' => $code])->assertStatus(422)
            ->assertJsonPath('code', 'km_sms_signup')->assertJsonPath('details.fields.consent', 'Üye olmak için onay kutusunu işaretleyin.');
        $this->postJson('/v1/auth/sms/enter', ['phone' => '+905339998877', 'code' => $code, 'name' => 'Fatma Şahin', 'consent' => true])->assertOk()
            ->assertJsonPath('method', 'sms')->assertJsonPath('next', 'app');
        $user = User::query()->where('phone', '+905339998877')->firstOrFail();
        $this->assertSame([Roles::MEMBER, 'Fatma Şahin', null], [(string) $user->role, (string) $user->display_name, $user->email]);
        $this->assertNotNull($user->phone_verified_at);
        $this->assertNotNull($user->consent_at);
    }

    public function test_sends_are_limited_per_number(): void
    {
        $this->sms();
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/v1/auth/sms/start', ['phone' => '+905321112244'])->assertOk();
        }
        $this->postJson('/v1/auth/sms/start', ['phone' => '+905321112244'])->assertStatus(429)->assertJsonPath('code', 'km_sms_login_rate');
        $this->assertCount(3, self::$sent);
    }
}
