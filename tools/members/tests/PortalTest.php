<?php

namespace Kodmob\Members\Tests;

use App\Core\Modules;
use App\Core\Portal\PortalRegistry;
use App\Core\Settings\SettingsService;
use App\Core\Support\Clock;
use App\Modules\Site\Render\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Kodmob\Members\AccountPages;
use Kodmob\Members\Members;
use Kodmob\Members\Organizations;
use Tests\TestCase;

/**
 * 3. Arayüz Portalı (PortalRegistry, rol bazlı erişim, gruplu menü, açılış sayfası ve public context):
 * dışarıdan giriş yapan üyelerin iş rolleri, yetkileri ve özel portal sayfaları sunucudan denetlenir.
 */
class PortalTest extends TestCase
{
    private const ENV = 'blog,briefs,members';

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
        PortalRegistry::reset();
        parent::tearDown();
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
    }

    /** @return array{0:int,1:string} üye kimliği ve oturum çerezi */
    private function member(string $name, string $email, array $roles = []): array
    {
        $res = $this->postJson('/v1/members/register', [
            'name' => $name,
            'email' => $email,
            'password' => 'Guclu-sifre-2026',
            'consent' => true,
            'website' => '',
            'started_at' => (int) (microtime(true) * 1000) - 10000,
            'locale' => 'tr',
        ])->assertOk();

        $id = (int) DB::table('members')->where('email', $email)->value('id');
        DB::table('members')->where('id', $id)->update(['email_verified_at' => Clock::now()]);
        if ($roles !== []) {
            DB::table('members')->where('id', $id)->update(['roles' => json_encode($roles)]);
        }

        return [$id, (string) $res->getCookie('km_member', false)?->getValue()];
    }

    private function asMember(string $cookie): self
    {
        $this->flushHeaders();

        return $this->withUnencryptedCookie('km_member', $cookie);
    }

    public function test_admin_assigns_member_roles_and_me_exposes_them(): void
    {
        [$memberId, $cookie] = $this->member('Deniz Demir', 'deniz@ornek.test');

        // Varsayılan rol: ['member'].
        $this->asMember($cookie)->getJson('/v1/members/me')->assertOk()
            ->assertJsonPath('member.roles', ['member'])
            ->assertJsonPath('roles', ['member']);

        $this->flushHeaders();
        $admin = $this->admin();

        PortalRegistry::defineRoles([
            'reviewer' => ['label' => 'İnceleyici', 'permissions' => ['items.review'], 'landing' => 'overview', 'order' => 20],
        ]);

        // Yönetici üyeye rol atar; geçersiz rol reddedilir.
        $this->putJson("/v1/admin/members/{$memberId}", ['roles' => ['Bad Role!']], $admin)->assertStatus(422);
        $this->putJson("/v1/admin/members/{$memberId}", ['roles' => ['reviewer']], $admin)->assertOk()
            ->assertJsonPath('roles', ['reviewer']);

        $list = $this->getJson('/v1/admin/members', $admin)->assertOk();
        $this->assertSame(['reviewer'], $list->json('items.0.roles'));
        $this->assertArrayHasKey('reviewer', $list->json('available_roles'));

        // Üyenin /members/me ve /members/portal yanıtı yeni rolü + yetkiyi taşır.
        $this->asMember($cookie)->getJson('/v1/members/me')->assertOk()
            ->assertJsonPath('roles', ['reviewer'])
            ->assertJsonPath('permissions', ['items.review'])
            ->assertJsonPath('landing', 'overview');
    }

    public function test_portal_groups_role_landing_and_server_page_authorization(): void
    {
        SettingsService::instance()->set(Organizations::SETTING, 'members');

        PortalRegistry::defineRoles([
            'operator' => [
                'label' => 'Operatör',
                'permissions' => ['board.view'],
                'landing' => 'ops-board',
                'order' => 20,
            ],
            'supervisor' => [
                'label' => 'Yetkili',
                'permissions' => ['board.view', 'board.manage'],
                'landing' => 'ops-manage',
                'order' => 40,
            ],
        ]);

        PortalRegistry::defineGroups([
            ['key' => 'operations', 'label' => ['tr' => 'Operasyon', 'en' => 'Operations'], 'icon' => 'calendar', 'order' => 5],
        ]);

        PortalRegistry::definePages([
            [
                'key' => 'ops-board',
                'path' => 'pano',
                'label' => ['tr' => 'Çalışma Panosu', 'en' => 'Work Board'],
                'icon' => 'grid',
                'group' => 'operations',
                'layout' => 'wide',
                'can' => 'perm:board.view',
                'order' => 10,
                'custom' => true,
            ],
            [
                'key' => 'ops-manage',
                'path' => 'yonetim',
                'label' => ['tr' => 'Yetkili Yönetimi', 'en' => 'Supervisor Control'],
                'icon' => 'sliders',
                'group' => 'operations',
                'layout' => 'full',
                'can' => 'role:supervisor|org.owner',
                'order' => 20,
                'custom' => true,
                'badge' => static fn (): int => 4,
            ],
        ]);

        [, $operatorCookie] = $this->member('Mert Ak', 'mert@ornek.test', ['operator']);
        [, $supervisorCookie] = $this->member('Selin Kaya', 'selin@ornek.test', ['operator', 'supervisor']);

        // Operatör yalnızca kendi sayfalarını görür; açılış sayfası ops-board (`pano`), yönetim sayfası hiç gelmez.
        $opRes = $this->asMember($operatorCookie)->getJson('/v1/members/portal?locale=tr')->assertOk();
        $opRes->assertJsonPath('landing', 'pano');
        $opKeys = array_column($opRes->json('pages'), 'key');
        $this->assertContains('ops-board', $opKeys);
        $this->assertNotContains('ops-manage', $opKeys);

        // Operatör yönetim sayfasını doğrudan isterse 404 alır.
        $this->asMember($operatorCookie)->getJson('/v1/members/portal/pages/ops-manage')->assertNotFound();
        $this->asMember($operatorCookie)->getJson('/v1/members/portal/pages/ops-board')->assertOk()
            ->assertJsonPath('key', 'ops-board')
            ->assertJsonPath('layout', 'wide')
            ->assertJsonPath('custom', true);

        // Modül çalışma zamanı sayfası (profile) da portal üzerinden parçasıyla döner.
        $this->asMember($operatorCookie)->getJson('/v1/members/portal/pages/profile?locale=tr')->assertOk()
            ->assertJsonPath('key', 'profile')
            ->assertJsonPath('custom', false)
            ->assertJsonPath('group', 'account');

        // Yetkili: yüksek öncelikli rolün açılış sayfası (`yonetim`) kazanır ve canlı rozet (`4`) gelir.
        $supRes = $this->asMember($supervisorCookie)->getJson('/v1/members/portal?locale=tr')->assertOk();
        $supRes->assertJsonPath('landing', 'yonetim');
        $managePage = collect($supRes->json('pages'))->firstWhere('key', 'ops-manage');
        $this->assertNotNull($managePage);
        $this->assertSame(4, $managePage['badge']);
        $this->assertSame('full', $managePage['layout']);
        $this->assertSame('operations', $supRes->json('groups.0.key'));

        $this->asMember($supervisorCookie)->getJson('/v1/members/portal/pages/ops-manage')->assertOk()
            ->assertJsonPath('layout', 'full')
            ->assertJsonPath('custom', true);
    }

    public function test_public_context_hydrates_guest_and_member_data(): void
    {
        // Ziyaretçide 401 dönmez; önbellekli public sayfalarda güvenle çağrılır.
        $this->getJson('/v1/members/context')->assertOk()
            ->assertJsonPath('signed_in', false)
            ->assertJsonPath('roles', [])
            ->assertJsonPath('data', []);

        PortalRegistry::defineRoles([
            'vip' => ['label' => 'VIP Üye', 'permissions' => ['vip.discounts'], 'order' => 30],
        ]);
        PortalRegistry::provideContext('banner', static fn (array $member): array => [
            'greeting' => 'Hoş geldin, '.$member['name'],
            'vip' => in_array('vip', $member['roles'], true),
        ]);

        [, $vipCookie] = $this->member('Ece Yılmaz', 'ece@ornek.test', ['vip']);

        $this->asMember($vipCookie)->getJson('/v1/members/context')->assertOk()
            ->assertJsonPath('signed_in', true)
            ->assertJsonPath('roles', ['vip'])
            ->assertJsonPath('permissions', ['vip.discounts'])
            ->assertJsonPath('data.banner.greeting', 'Hoş geldin, Ece Yılmaz')
            ->assertJsonPath('data.banner.vip', true);
    }

    /** Kurum silinirken yalnızca bu açılışta kaydedilen kancalar çalışır (önceki açılışın / kapanan paketin kancası değil). */
    public function test_org_delete_hooks_belong_to_the_current_boot(): void
    {
        $calls = [];
        $org = static fn (string $slug) => (int) DB::table('member_orgs')->insertGetId(['name' => $slug, 'slug' => $slug, 'status' => 'active', 'created_at' => Clock::now()]);
        Organizations::onDelete(static function (int $id) use (&$calls) {
            $calls[] = "eski:{$id}";
        });
        Modules::booting();
        Organizations::delete($first = $org('birinci'));
        $this->assertSame([], $calls, 'önceki açılışın kancası çalışmaz');

        Organizations::onDelete(static function (int $id) use (&$calls) {
            $calls[] = "yeni:{$id}";
        });
        Organizations::delete($second = $org('ikinci'));
        $this->assertSame(["yeni:{$second}"], $calls);
        $this->assertFalse(DB::table('member_orgs')->whereIn('id', [$first, $second])->exists());
    }

    /** Paket Hesabım'ın sırasını (10 Genel bakış, 20 Profil…) kullanınca çekirdeğin sayfası önce gelir; küçük sıra öne geçer. */
    public function test_package_page_with_same_order_follows_core_page(): void
    {
        PortalRegistry::definePages([
            ['key' => 'aaa-lisanslarim', 'label' => 'Lisanslarım', 'module' => 'paket', 'page' => 'x', 'order' => 10],
            ['key' => 'aaa-destek', 'label' => 'Destek', 'module' => 'paket', 'page' => 'x', 'order' => 20],
            ['key' => 'aaa-evim', 'label' => 'Evim', 'module' => 'paket', 'page' => 'x', 'order' => 2],
        ]);

        // Kurulu başka paketlerin sayfaları (Nöbet…) aradadır: sıra yalnızca bu sayfalar arasında.
        $mine = ['aaa-evim', 'overview', 'aaa-lisanslarim', 'profile', 'aaa-destek'];
        $keys = array_values(array_intersect(array_keys(AccountPages::defined()), $mine));
        $this->assertSame($mine, $keys);
    }

    public function test_account_page_moves_to_portal_when_portal_is_on(): void
    {
        $site = $this->storage.'/site-portal';
        File::copyDirectory(base_path('tests/fixtures/site'), $site);
        $file = $site.'/km-manifest.json';
        $manifest = json_decode((string) file_get_contents($file), true);
        $manifest['routes'][] = ['name' => 'account', 'locale' => 'tr', 'path' => '/hesap/', 'shell' => 'tr/index.html', 'needs' => [], 'sitemap' => false];
        file_put_contents($file, json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        config(['kodmob.site_root' => $site]);

        // Portal kapalı: Hesabım kendi adresinde.
        $this->assertSame('page', Router::load($site)->match('/hesap/')['kind']);
        $this->assertStringEndsWith('/hesap/?dogrula=x', Members::pageUrl('tr', ['dogrula' => 'x']));

        // Portal açık: Hesabım portala gider (sorguyu render.php ekler); e-postalardaki bağlantılar da portala.
        $manifest['portal'] = ['path' => '/app/', 'loginPath' => '/app/giris'];
        file_put_contents($file, json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->assertSame(['kind' => 'redirect', 'location' => '/app/', 'code' => 302], Router::load($site)->match('/hesap/'));
        $this->assertSame('page', Router::load($site)->match('/')['kind'], 'diğer sayfalar etkilenmez');
        $this->assertStringEndsWith('/app/?dogrula=x', Members::pageUrl('tr', ['dogrula' => 'x']));
    }
}
