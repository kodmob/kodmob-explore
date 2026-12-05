<?php

namespace Kodmob\Members\Tests;

use App\Core\Settings\SettingsService;
use App\Core\Support\Paths;
use App\Modules\Content\Backup;
use App\Modules\Media\MediaUsage;
use App\Modules\Site\Render\Router;
use App\Modules\Site\Render\SitePage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Kodmob\Members\MemberContent;
use Kodmob\Members\MemberProfile;
use Tests\Support\Portfolio\ProjectType;
use Tests\Support\Portfolio\ReferenceType;
use Tests\Support\Portfolio\ServiceType;
use Tests\Support\Taxonomy\AdType;
use Tests\Support\Taxonomy\TagType;
use Tests\Support\Taxonomy\TopicType;
use Tests\TestCase;

/**
 * Üye profili (Faz 3.1, Modules\Members\MemberProfile): kullanıcı adı (üretim, çakışma, değiştirme, eski adresin
 * yönlenmesi), telefon, gizlilik, herkese açık profil sayfası (sunucuda, <head>, noindex), avatar, yedek.
 */
class MemberProfileTest extends TestCase
{
    private const ENV = 'blog,briefs,members';

    protected const CONTENT_TYPES = [ProjectType::class, ServiceType::class, ReferenceType::class, TopicType::class, TagType::class, AdType::class];

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
        $this->withCredentials();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response("0000000000000000000000000000000000A:1\n", 200)]);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
    }

    private function register(string $name, string $email): TestResponse
    {
        $res = $this->postJson('/v1/members/register', [
            'name' => $name, 'email' => $email, 'password' => 'Guclu-sifre-2026', 'consent' => true, 'website' => '',
            'started_at' => (int) (microtime(true) * 1000) - 10000, 'locale' => 'tr',
        ])->assertOk();
        DB::table('members')->where('email', $email)->update(['email_verified_at' => now()]);
        $this->withUnencryptedCookie('km_member', (string) $res->getCookie('km_member', false)?->getValue());

        return $res;
    }

    /** @return array{0:int,1:string,2:array} durum, HTML, başlıklar */
    private function render(string $path): array
    {
        $router = Router::load(Paths::siteRoot());

        return (new SitePage($router))->render($router->match($path), $path) + [2 => []];
    }

    private function image(): int
    {
        $path = tempnam(sys_get_temp_dir(), 'kmimg').'.png';
        imagepng(imagecreatetruecolor(40, 40), $path);

        return (int) $this->post('/v1/members/media', ['file' => new UploadedFile($path, 'yuz.png', 'image/png', null, true)], ['Accept' => 'application/json'])->assertOk()->json('image.id');
    }

    public function test_username_privacy_and_public_page(): void
    {
        // Kullanıcı adı addan; çakışırsa sayı.
        $this->register('Ayşe Yılmaz', 'ayse@ornek.test')->assertJsonPath('member.username', 'ayse-yilmaz');
        $this->register('Ayşe Yılmaz', 'ayse2@ornek.test')->assertJsonPath('member.username', 'ayse-yilmaz-2');
        $me = $this->getJson('/v1/members/me')->assertOk()->json('profile');
        $this->assertSame(['phone' => false, 'about' => true], $me['privacy'], 'telefon kapalı, hakkında açık');
        $this->assertSame('/uye/ayse-yilmaz-2/', $me['url']);

        // Geçersiz ve alınmış ad; telefon biçimi ve çakışması.
        $this->putJson('/v1/members/me', ['username' => 'admin'])->assertStatus(422)->assertJsonStructure(['details' => ['fields' => ['username']]]);
        $this->putJson('/v1/members/me', ['username' => 'ayse-yilmaz'])->assertStatus(422)->assertJsonPath('details.fields.username', 'Bu kullanıcı adı alınmış.');
        $this->putJson('/v1/members/me', ['phone' => '12'])->assertStatus(422)->assertJsonStructure(['details' => ['fields' => ['phone']]]);
        $this->putJson('/v1/members/me', [
            'username' => 'Ayse-Tarla', 'phone' => '0532 111 22 33', 'values' => ['about' => 'Organik çiftlik, Konya.'],
        ])->assertOk()->assertJsonPath('profile.username', 'ayse-tarla')->assertJsonPath('profile.phone', '+905321112233');

        // Herkese açık sayfa: ad, hakkında; telefon ve e-posta yok; kaydı olmayan profil noindex.
        [$status, $html] = $this->render('/uye/ayse-tarla/');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<title>Ayşe Yılmaz · Kodmob</title>', $html);
        $this->assertStringContainsString('x-text="$store.km.member.name">Ayşe Yılmaz</h1>', $html);
        $this->assertStringContainsString('Organik çiftlik, Konya.', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://kodmob.test/uye/ayse-tarla/">', $html);
        $this->assertStringContainsString('noindex', $html);
        $this->assertStringNotContainsString('905321112233', $html);
        $this->assertStringNotContainsString('ayse2@ornek.test', $html);
        $this->assertStringNotContainsString('_head', $html, 'iç anahtarlar sayfa verisine girmez');

        // Eski ad yeni adrese; olmayan ad bulunamadı.
        [$status, , $headers] = $this->render('/uye/ayse-yilmaz-2/');
        $this->assertSame([301, '/uye/ayse-tarla/'], [$status, $headers['Location'] ?? null]);
        $this->assertSame(404, $this->render('/uye/olmayan-uye/')[0]);
        // Eski adı başkası alamaz.
        $this->register('Mehmet', 'mehmet@ornek.test');
        $this->putJson('/v1/members/me', ['username' => 'ayse-yilmaz-2'])->assertStatus(422);
        $this->putJson('/v1/members/me', ['phone' => '+90 532 111 22 33'])->assertStatus(422)->assertJsonPath('details.fields.phone', 'Bu telefon başka bir hesapta kayıtlı.');

        // Avatar: yalnızca kendi görseli; Medya'da kullanılıyor.
        $mehmetImage = $this->image();
        $this->withUnencryptedCookie('km_member', '');
        $this->register('Ayşe Yılmaz', 'ayse3@ornek.test');
        $this->putJson('/v1/members/me', ['avatar' => $mehmetImage])->assertStatus(422)->assertJsonStructure(['details' => ['fields' => ['avatar']]]);
    }

    public function test_page_shows_listings_and_phone_when_opened_and_ends_with_account(): void
    {
        SettingsService::instance()->set(MemberContent::REVIEW, false);
        $this->register('Ali Veli', 'ali@ornek.test');
        $avatar = $this->image();
        $this->putJson('/v1/members/me', ['avatar' => $avatar, 'privacy' => ['phone' => true], 'phone' => '+905551112233'])->assertOk()
            ->assertJsonPath('profile.privacy.phone', true);
        $this->assertTrue(MediaUsage::inUse($avatar));
        $this->postJson('/v1/members/content/ads?locale=tr', ['status' => 'publish', 'values' => ['title' => 'Kuru incir']])->assertOk();

        // Sayfa verisi: kayıtları ve açılan telefon; iç anahtarlar yok.
        $data = $this->getJson('/v1/page-data?route=member&locale=tr&slug=ali-veli')->assertOk()->json();
        $this->assertSame(['Kuru incir'], array_column($data['memberItems'], 'title'));
        $this->assertSame([['content:ads', 'İlanlar', ['Kuru incir']]], array_map(fn ($s) => [$s['key'], $s['label'], array_column($s['items'], 'title')], $data['memberSections']));

        // Modülün bölümü (K7): kendi ayarıyla; içerik bölümü yönetici ayarıyla kapanır.
        MemberProfile::section('notes', 'Notları', fn (int $id, string $locale) => [['title' => 'İlk not', 'url' => '/not/1/', 'text' => 'Merhaba']]);
        SettingsService::instance()->set(MemberProfile::SHOW_CONTENT, false);
        $sections = $this->getJson('/v1/page-data?route=member&locale=tr&slug=ali-veli')->json('memberSections');
        $this->assertSame([['notes', 'Notları']], array_map(fn ($s) => [$s['key'], $s['label']], $sections));
        SettingsService::instance()->set(MemberProfile::SHOW_CONTENT, true);
        $this->assertSame('+905551112233', $data['member']['phone']);
        $this->assertArrayNotHasKey('_head', $data);
        $this->assertArrayNotHasKey('email', $data['member']);
        [, $html] = $this->render('/uye/ali-veli/');
        $this->assertStringNotContainsString('noindex', $html, 'kaydı olan profil dizine açık');
        $this->assertStringContainsString('Kuru incir', $html);

        // Yedek: avatar görseli yedeğe girer (üyeler kişisel parça).
        $backup = (new Backup)->export(true);
        $this->assertArrayHasKey((string) $avatar, (array) $backup['media']);
        $this->assertArrayNotHasKey((string) $avatar, (array) (new Backup)->export(false)['media']);

        // Hesap silinir: profil bulunamadı, avatar bırakılır.
        $this->postJson('/v1/members/delete', ['password' => 'Guclu-sifre-2026', 'confirm' => 'SİL'])->assertOk();
        $this->assertSame(404, $this->render('/uye/ali-veli/')[0]);
        $this->assertFalse(MediaUsage::inUse($avatar));
    }
}
