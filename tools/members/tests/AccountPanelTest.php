<?php

namespace Kodmob\Members\Tests;

use App\Core\Extensions\Extensions;
use App\Core\Mail\SiteMail;
use App\Core\ModuleState;
use App\Core\Settings\SettingsService;
use App\Core\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Kodmob\Members\Organizations;
use Tests\TestCase;

/**
 * Üye paneli ve kurumlar (docs/uye-paneli-raporu.md; AccountPages, Organizations): menü ve sayfanın parçası yalnızca
 * koşulu tutan üyeye gider; kurumda rol her uçta sunucuda denetlenir; sahiplik devredilir; panel bütün kurumları görür.
 */
class AccountPanelTest extends TestCase
{
    private const ENV = 'blog,briefs,members';

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
        // Kurulu başka paketlerin Hesabım sayfaları (Mesajlar, Nöbet…) menüye girmesin: yalnızca üyeliğinkiler. Mağaza
        // da kapalı (Siparişlerim onunla açılır).
        foreach (Extensions::loaded() as $key => $tool) {
            if ($key !== 'members' && ($tool->accountPages !== [] || $key === 'commerce')) {
                ModuleState::set($key, false);
            }
        }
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

    /** @return array{0:int,1:string} üye kimliği ve oturum çerezi */
    private function member(string $name, string $email, bool $verified = true): array
    {
        $res = $this->postJson('/v1/members/register', [
            'name' => $name, 'email' => $email, 'password' => 'Guclu-sifre-2026', 'consent' => true, 'website' => '',
            'started_at' => (int) (microtime(true) * 1000) - 10000, 'locale' => 'tr',
        ])->assertOk();
        $id = (int) DB::table('members')->where('email', $email)->value('id');
        if ($verified) {
            DB::table('members')->where('id', $id)->update(['email_verified_at' => Clock::now()]);
        }

        return [$id, (string) $res->getCookie('km_member', false)?->getValue()];
    }

    private function asMember(string $cookie): self
    {
        $this->flushHeaders();

        return $this->withUnencryptedCookie('km_member', $cookie);
    }

    /** @return list<string> menüdeki sayfa anahtarları */
    private function menu(string $cookie, int $org = 0): array
    {
        return array_column($this->asMember($cookie)->getJson('/v1/members/account?locale=tr'.($org ? "&org={$org}" : ''))->assertOk()->json('pages'), 'key');
    }

    /** Son giden davet e-postasının anahtarı. */
    private function inviteToken(): string
    {
        $token = '';
        Mail::assertSent(SiteMail::class, function (SiteMail $mail) use (&$token) {
            parse_str((string) parse_url((string) ($mail->action['url'] ?? ''), PHP_URL_QUERY), $query);
            $token = (string) ($query['davet'] ?? $token);

            return true;
        });

        return $token;
    }

    public function test_menu_and_page_parts_follow_the_member(): void
    {
        $this->getJson('/v1/members/account')->assertStatus(401);
        [, $ayse] = $this->member('Ayşe Yılmaz', 'ayse@ornek.test');

        // Kurumlar kapalı, Mağaza yok, üyenin girdiği tür yok: yalnızca kendi sayfaları.
        $res = $this->asMember($ayse)->getJson('/v1/members/account?locale=tr')->assertOk()
            ->assertJsonPath('org', null)->assertJsonPath('orgs', [])->assertJsonPath('orgs_mode', 'off');
        $this->assertSame(['overview', 'profile', 'security'], array_column($res->json('pages'), 'key'));
        $this->assertSame('Genel bakış', $res->json('pages.0.label'));
        $this->assertSame('Overview', $this->asMember($ayse)->getJson('/v1/members/account?locale=en')->json('pages.0.label'));

        // Sayfanın parçası: HTML, betik, metinler; menüde olmayan sayfa hiç gelmez.
        $part = $this->asMember($ayse)->getJson('/v1/members/account/pages/profile?locale=tr')->assertOk();
        $this->assertStringContainsString('no-store', (string) $part->headers->get('Cache-Control'));
        $this->assertStringContainsString('x-data="accountProfile"', (string) $part->json('html'));
        $this->assertStringContainsString('/site/account-profile.js', (string) $part->json('script'));
        $this->assertSame('Bilgileriniz kaydedildi.', $part->json('strings.account.saved'));
        $this->asMember($ayse)->getJson('/v1/members/account/pages/orders')->assertNotFound();
        $this->asMember($ayse)->getJson('/v1/members/account/pages/org-members')->assertNotFound();
        $this->asMember($ayse)->getJson('/v1/members/account/pages/yok')->assertNotFound();
        $this->asMember($ayse)->getJson('/v1/members/orgs')->assertNotFound()->assertJsonPath('code', 'km_org_off');
    }

    public function test_organization_roles_invites_and_handover(): void
    {
        SettingsService::instance()->set(Organizations::SETTING, 'members');
        [$ayseId, $ayse] = $this->member('Ayşe Yılmaz', 'ayse@ornek.test');
        [$aliId, $ali] = $this->member('Ali Kaya', 'ali@ornek.test');
        [, $cem] = $this->member('Cem Can', 'cem@ornek.test', verified: false);

        // Doğrulanmamış üye kurum açamaz; doğrulanmış açar ve sahibi olur.
        $this->asMember($cem)->postJson('/v1/members/orgs', ['name' => 'Cem Ekibi'])->assertForbidden()->assertJsonPath('code', 'km_org_verify');
        $org = (int) $this->asMember($ayse)->postJson('/v1/members/orgs', ['name' => 'Merkez Hastanesi'])->assertCreated()->json('org.id');
        $this->assertSame('merkez-hastanesi', DB::table('member_orgs')->where('id', $org)->value('slug'));
        $this->assertSame(['overview', 'profile', 'orgs', 'security', 'org-members'], $this->menu($ayse));
        $this->asMember($ayse)->getJson('/v1/members/account')->assertJsonPath('org.id', $org)->assertJsonPath('org.role', 'owner');

        // Ali kurumda değil: kurumun sayfaları ve uçları kapalı.
        $this->assertNotContains('org-members', $this->menu($ali, $org));
        $this->asMember($ali)->getJson("/v1/members/account/pages/org-members?org={$org}")->assertNotFound();
        $this->asMember($ali)->getJson("/v1/members/orgs/{$org}/members")->assertForbidden();

        // Davet: e-posta + bildirim; başka e-postanın üyesi anahtarla katılamaz, sahibi katılır.
        $this->asMember($ayse)->postJson("/v1/members/orgs/{$org}/invites", ['email' => 'ALI@ornek.test', 'role' => 'member', 'title' => 'Hemşire'])->assertCreated()
            ->assertJsonPath('invites.0.email', 'ali@ornek.test');
        $token = $this->inviteToken();
        $this->assertSame(48, strlen($token));
        $this->assertSame(64, strlen((string) DB::table('member_org_invites')->value('token_hash')), 'anahtarın yalnızca özeti saklanır');
        $this->assertSame(1, DB::table('member_notifications')->where('member_id', $aliId)->where('type', 'org.invite')->count());
        $this->asMember($ali)->getJson('/v1/members/account')->assertJsonPath('invites', 1);
        $this->asMember($cem)->postJson('/v1/members/orgs/accept', ['token' => $token])->assertForbidden();
        $this->asMember($ali)->postJson('/v1/members/orgs/accept', ['token' => $token])->assertOk()->assertJsonPath('org.name', 'Merkez Hastanesi');
        $this->asMember($ali)->postJson('/v1/members/orgs/accept', ['token' => $token])->assertStatus(422);

        // Üye: kurumun yönetim sayfası yok, davet edemez; menüde kurumlarım.
        $this->assertSame(['overview', 'profile', 'orgs', 'security'], $this->menu($ali, $org));
        $this->asMember($ali)->postJson("/v1/members/orgs/{$org}/invites", ['email' => 'x@ornek.test'])->assertForbidden();

        // Sahip rolü değiştirir (unvan gövdede yoksa değişmez); yönetici olan Ali yönetim sayfasını görür ama rol veremez.
        $this->asMember($ayse)->putJson("/v1/members/orgs/{$org}/members/{$aliId}", ['role' => 'manager'])->assertOk()
            ->assertJsonPath('members.1.title', 'Hemşire');
        $this->assertContains('org-members', $this->menu($ali, $org));
        $this->asMember($ali)->putJson("/v1/members/orgs/{$org}/members/{$ayseId}", ['role' => 'member'])->assertForbidden();
        $this->asMember($ali)->postJson("/v1/members/orgs/{$org}/invites", ['email' => 'x@ornek.test', 'role' => 'manager'])->assertForbidden();
        $this->asMember($ali)->deleteJson("/v1/members/orgs/{$org}/members/{$ayseId}")->assertForbidden();

        // Son sahip ne düşürülür ne çıkarılır.
        $this->asMember($ayse)->putJson("/v1/members/orgs/{$org}/members/{$ayseId}", ['role' => 'manager'])->assertStatus(422)->assertJsonPath('code', 'km_org_last_owner');

        // Sahip hesabını silerse sahiplik yöneticiye geçer; kurum yaşar.
        $this->asMember($ayse)->postJson('/v1/members/delete', ['password' => 'Guclu-sifre-2026', 'confirm' => 'SİL'])->assertOk();
        $this->assertSame('owner', Organizations::role($org, $aliId));

        // Kurum silinirken modüllerin işlevi çalışır; Ali'nin menüsünden kurum gider.
        $deleted = [];
        Organizations::onDelete(static function (int $id) use (&$deleted) {
            $deleted[] = $id;
        });
        $this->asMember($ali)->deleteJson("/v1/members/orgs/{$org}")->assertOk();
        $this->assertSame([$org], $deleted);
        $this->assertSame(0, DB::table('member_org_members')->count());
        $this->asMember($ali)->getJson('/v1/members/account')->assertJsonPath('org', null);
    }

    public function test_panel_users_move_to_members(): void
    {
        $this->admin();
        $this->as('editor', 'ogretmen');
        $this->as('author', 'yazar');
        $org = Organizations::create('Kuzey Okulu')['id'];

        // Deneme: hiçbir şey yazılmaz.
        $this->artisan('kodmob:users-to-members', ['--role' => ['editor', 'admin'], '--org' => $org, '--dry-run' => true])->assertExitCode(0);
        $this->assertSame(0, DB::table('members')->count());

        $this->artisan('kodmob:users-to-members', ['--role' => ['editor', 'admin'], '--org' => $org, '--passive' => true])
            ->expectsOutputToContain('1 yeni üye')->assertExitCode(0);
        // Yönetici taşınmaz; öğretmen üye oldu, şifresiyle Hesabım'a girer, kurumda; panel hesabı pasif.
        $this->assertSame(['ogretmen@kodmob.test'], DB::table('members')->pluck('email')->all());
        $this->assertNotNull(DB::table('members')->value('email_verified_at'));
        $this->assertSame('member', Organizations::role($org, (int) DB::table('members')->value('id')));
        $this->assertSame('passive', DB::table('users')->where('username', 'ogretmen')->value('status'));
        $this->assertSame('active', DB::table('users')->where('username', 'yazar')->value('status'));
        $this->assertSame('active', DB::table('users')->where('username', 'yonetici')->value('status'));
        $this->postJson('/v1/members/login', ['email' => 'ogretmen@kodmob.test', 'password' => 'gizli-sifre-123'])->assertOk();

        // İkinci kez: var olan üye kullanılır.
        $this->artisan('kodmob:users-to-members', ['--role' => ['author']])->expectsOutputToContain('1 yeni üye')->assertExitCode(0);
        $this->artisan('kodmob:users-to-members')->assertExitCode(1);
    }

    public function test_panel_sees_every_organization(): void
    {
        SettingsService::instance()->set(Organizations::SETTING, 'admins');
        [$ayseId, $ayse] = $this->member('Ayşe Yılmaz', 'ayse@ornek.test');
        // admins: üye kurum açamaz.
        $this->asMember($ayse)->postJson('/v1/members/orgs', ['name' => 'Ekip'])->assertForbidden()->assertJsonPath('code', 'km_org_create_off');

        $this->flushHeaders();
        $admin = $this->admin();
        $this->postJson('/v1/admin/member-orgs', ['name' => 'Kuzey Okulu', 'owner' => 'yok@ornek.test'], $admin)->assertStatus(422);
        $org = (int) $this->postJson('/v1/admin/member-orgs', ['name' => 'Kuzey Okulu', 'owner' => 'AYSE@ornek.test'], $admin)->assertOk()->json('org.id');
        $this->getJson('/v1/admin/member-orgs?search=kuzey', $admin)->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.owners', 'Ayşe Yılmaz')->assertJsonPath('items.0.members', 1)->assertJsonPath('mode', 'admins');
        $this->getJson('/v1/admin/member-orgs', $this->as('author'))->assertForbidden();
        $this->assertSame(1, DB::table('events')->where('event_type', 'member_orgs.created')->count());

        // Panel rolü kural aramadan değiştirir ama son sahibi düşüremez.
        $this->putJson("/v1/admin/member-orgs/{$org}/members/{$ayseId}", ['role' => 'member'], $admin)->assertStatus(422);
        $this->postJson("/v1/admin/member-orgs/{$org}/invites", ['email' => 'ali@ornek.test', 'role' => 'manager'], $admin)->assertOk()->assertJsonPath('invites.0.role', 'manager');

        // Kapalı kurum üyenin menüsünden çıkar.
        $this->putJson("/v1/admin/member-orgs/{$org}", ['status' => 'closed'], $admin)->assertOk()->assertJsonPath('org.status', 'closed');
        $this->asMember($ayse)->getJson('/v1/members/account')->assertJsonPath('orgs', [])->assertJsonPath('org', null);

        $this->flushHeaders();
        $this->deleteJson("/v1/admin/member-orgs/{$org}", [], $admin)->assertOk();
        $this->assertSame(0, DB::table('member_orgs')->count());
        $this->assertSame(0, DB::table('member_org_invites')->count());
    }
}
