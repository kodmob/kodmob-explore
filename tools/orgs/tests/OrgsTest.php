<?php

namespace Kodmob\Orgs\Tests;

use App\Core\Mail\SiteMail;
use App\Core\Security\Roles;
use App\Core\Settings\SettingsService;
use App\Core\Support\Clock;
use App\Modules\Account\AccountErasure;
use App\Modules\Account\AppUrl;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\TokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Kodmob\Orgs\Orgs;
use Tests\Support\LegacyMembers;
use Tests\TestCase;

/**
 * Kurumlar paketi (6.0 aşama 3g2): kişinin uçları (Üye de), roller ve davetler, yönetimin kuş bakışı, telefonla davet,
 * hesap silinirken sahiplik devri, Site üyeliğinin kurumlarının kopyalanması, app sayfası (K63).
 */
class OrgsTest extends TestCase
{
    private const ENV = 'blog,briefs,orgs';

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

    /** @return array{0:User,1:array<string,string>} Üye ve oturumu */
    private function person(string $username, bool $verified = true, array $extra = []): array
    {
        $user = User::query()->create($extra + [
            'username' => $username, 'email' => $username.'@ornek.test', 'display_name' => ucfirst($username), 'password' => 'gizli-sifre-123',
            'role' => Roles::MEMBER, 'status' => User::ACTIVE, 'email_verified_at' => $verified ? now() : null,
        ]);
        $token = app(TokenService::class)->issue($user, Request::create('/'))['token'];

        return [$user, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']];
    }

    private function inviteLink(): string
    {
        $url = '';
        Mail::assertSent(SiteMail::class, function (SiteMail $mail) use (&$url) {
            $url = (string) ($mail->action['url'] ?? '');

            return str_starts_with($mail->subjectLine, 'Davet: ');
        });

        return $url;
    }

    public function test_roles_invites_and_handover(): void
    {
        SettingsService::instance()->set(Orgs::SETTING, 'members');
        [$ayse, $h1] = $this->person('ayse');
        [$ali, $h2] = $this->person('ali');
        [, $h3] = $this->person('cem', verified: false);

        // Doğrulanmamış kişi kurum açamaz; doğrulanmış açar ve sahibi olur.
        $this->postJson('/v1/orgs', ['name' => 'Cem Ekibi'], $h3)->assertForbidden()->assertJsonPath('code', 'km_org_verify');
        $org = (int) $this->postJson('/v1/orgs', ['name' => 'Merkez Hastanesi'], $h1)->assertCreated()->json('org.id');
        $this->assertSame('merkez-hastanesi', DB::table('orgs')->where('id', $org)->value('slug'));
        $this->getJson('/v1/orgs', $h1)->assertOk()->assertJsonPath('mode', 'members')->assertJsonPath('orgs.0.role', 'owner');

        // Ali kurumda değil: kurumun kişileri kapalı.
        $this->getJson("/v1/orgs/{$org}/members", $h2)->assertForbidden();

        // Davet: e-posta (app'in Kurumlarım adresi) + app'te bildirim; başka e-postanın kişisi katılamaz, sahibi katılır.
        $this->postJson("/v1/orgs/{$org}/invites", ['email' => 'ALI@ornek.test', 'role' => 'member', 'title' => 'Hemşire'], $h1)->assertCreated()
            ->assertJsonPath('invites.0.email', 'ali@ornek.test');
        $link = $this->inviteLink();
        $this->assertStringContainsString('/app/kurumlarim?davet=', $link);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $token = (string) $query['davet'];
        $this->assertSame(48, strlen($token));
        $this->assertSame(64, strlen((string) DB::table('org_invites')->value('token_hash')), 'anahtarın yalnızca özeti saklanır');
        $this->assertSame(1, DB::table('notifications')->where('user_id', $ali->id)->where('type', 'orgs.invite')->where('surface', 'app')->count());
        $this->getJson('/v1/orgs', $h2)->assertJsonPath('invites.0.org', 'Merkez Hastanesi');
        $this->postJson('/v1/orgs/accept', ['token' => $token], $h3)->assertForbidden();
        $this->postJson('/v1/orgs/accept', ['token' => $token], $h2)->assertOk()->assertJsonPath('org.name', 'Merkez Hastanesi');
        $this->postJson('/v1/orgs/accept', ['token' => $token], $h2)->assertStatus(422);

        // Üye davet edemez.
        $this->postJson("/v1/orgs/{$org}/invites", ['email' => 'x@ornek.test'], $h2)->assertForbidden();

        // Sahip rolü değiştirir (unvan gövdede yoksa değişmez); yönetici olan Ali kişileri görür ama rol veremez.
        $this->putJson("/v1/orgs/{$org}/members/{$ali->id}", ['role' => 'manager'], $h1)->assertOk()->assertJsonPath('members.1.title', 'Hemşire');
        $this->getJson("/v1/orgs/{$org}/members", $h2)->assertOk()->assertJsonPath('role', 'manager');
        $this->putJson("/v1/orgs/{$org}/members/{$ayse->id}", ['role' => 'member'], $h2)->assertForbidden();
        $this->postJson("/v1/orgs/{$org}/invites", ['email' => 'x@ornek.test', 'role' => 'manager'], $h2)->assertForbidden();
        $this->deleteJson("/v1/orgs/{$org}/members/{$ayse->id}", [], $h2)->assertForbidden();

        // Son sahip ne düşürülür ne çıkarılır.
        $this->putJson("/v1/orgs/{$org}/members/{$ayse->id}", ['role' => 'manager'], $h1)->assertStatus(422)->assertJsonPath('code', 'km_org_last_owner');

        // Kişinin verisinde kurumları; hesabını silerse sahiplik yöneticiye geçer, kurum yaşar.
        $this->assertSame('Merkez Hastanesi', $this->getJson('/v1/me/export', $h1)->assertOk()->json('modules.orgs.0.name'));
        AccountErasure::purge($ayse);
        $this->assertSame('owner', Orgs::role($org, (int) $ali->id));

        // Kurum silinirken modüllerin işlevi çalışır.
        $deleted = [];
        Orgs::onDelete(static function (int $id) use (&$deleted) {
            $deleted[] = $id;
        });
        $this->deleteJson("/v1/orgs/{$org}", [], $h2)->assertOk();
        $this->assertSame([$org], $deleted);
        $this->assertSame(0, DB::table('org_members')->count());
        $this->getJson('/v1/orgs', $h2)->assertJsonPath('orgs', []);
    }

    public function test_management_sees_every_org(): void
    {
        SettingsService::instance()->set(Orgs::SETTING, 'admins');
        [$ayse, $h1] = $this->person('ayse');
        // admins: kişi kurum açamaz.
        $this->postJson('/v1/orgs', ['name' => 'Ekip'], $h1)->assertForbidden()->assertJsonPath('code', 'km_org_create_off');

        $admin = $this->admin();
        $this->postJson('/v1/admin/orgs', ['name' => 'Kuzey Okulu', 'owner' => 'yok@ornek.test'], $admin)->assertStatus(422);
        $org = (int) $this->postJson('/v1/admin/orgs', ['name' => 'Kuzey Okulu', 'owner' => 'AYSE@ornek.test'], $admin)->assertOk()->json('org.id');
        $this->getJson('/v1/admin/orgs?search=kuzey', $admin)->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.owners', 'Ayse')->assertJsonPath('items.0.members', 1)->assertJsonPath('mode', 'admins');
        $this->getJson('/v1/admin/orgs', $this->as('author'))->assertForbidden();
        $this->getJson('/v1/admin/orgs', $h1)->assertForbidden();
        $this->assertSame(1, DB::table('events')->where('event_type', 'member_orgs.created')->count());

        // Yönetim rolü kural aramadan değiştirir ama son sahibi düşüremez.
        $this->putJson("/v1/admin/orgs/{$org}/members/{$ayse->id}", ['role' => 'member'], $admin)->assertStatus(422);
        $this->postJson("/v1/admin/orgs/{$org}/invites", ['email' => 'ali@ornek.test', 'role' => 'manager'], $admin)->assertOk()->assertJsonPath('invites.0.role', 'manager');

        // Kapalı kurum kişinin listesinden çıkar.
        $this->putJson("/v1/admin/orgs/{$org}", ['status' => 'closed'], $admin)->assertOk()->assertJsonPath('org.status', 'closed');
        $this->getJson('/v1/orgs', $h1)->assertJsonPath('orgs', []);

        $this->deleteJson("/v1/admin/orgs/{$org}", [], $admin)->assertOk();
        $this->assertSame(0, DB::table('orgs')->count());
        $this->assertSame(0, DB::table('org_invites')->count());
    }

    public function test_phone_invite_is_for_the_verified_number(): void
    {
        [, $h1] = $this->person('ayse');
        $org = Orgs::create('Kuzey Eczanesi', $this->userIdOf('ayse'))['id'];
        $this->postJson("/v1/orgs/{$org}/invites", ['email' => '0532 111 22 33'], $h1)->assertCreated()->assertJsonPath('invites.0.contact', '+905321112233');

        // Aynı numara doğrulanmamışsa davet görünmez; doğrulanmışsa görünür ve katılır. Başka numaranın kişisi katılamaz.
        [, $h2] = $this->person('telefonsuz', extra: ['email' => null, 'phone' => '+905321112233']);
        $this->getJson('/v1/orgs', $h2)->assertJsonPath('invites', []);
        [, $h3] = $this->person('baska', extra: ['email' => null, 'phone' => '+905329998877', 'phone_verified_at' => now()]);
        $invite = (int) DB::table('org_invites')->value('id');
        $this->postJson('/v1/orgs/accept', ['invite' => $invite], $h3)->assertForbidden()->assertJsonPath('code', 'km_org_invite_phone');
        DB::table('users')->where('username', 'telefonsuz')->update(['phone_verified_at' => Clock::now()]);
        $this->getJson('/v1/orgs', $h2)->assertJsonPath('invites.0.org', 'Kuzey Eczanesi');
        $this->postJson('/v1/orgs/accept', ['invite' => $invite], $h2)->assertOk();
        $this->assertSame('member', Orgs::role($org, $this->userIdOf('telefonsuz')));
    }

    public function test_app_page_and_copy_from_site_membership(): void
    {
        // App sayfası (K63): adres ve ad iki dilde, şablon dil başına; e-postadaki adres de aynı tablodan.
        $page = collect($this->getJson('/v1/extensions')->assertOk()->json('app'))->firstWhere('key', 'orgs');
        $this->assertSame(['tr' => 'kurumlarim', 'en' => 'organizations'], $page['path']);
        $this->assertSame('Organizations', $page['label']['en']);
        $this->assertStringContainsString('/api/v1/extensions/orgs/app/orgs.en.html', $page['template']['en']);
        $this->get('/v1/extensions/orgs/app/orgs.js')->assertOk();
        // Derlemesiz test sitesinde app yalnızca Türkçe (adresin dili sitenin dillerinden; SiteManifest::pageIn).
        $this->assertSame('/app/kurumlarim?davet=ab', AppUrl::to('orgs', 'tr', ['davet' => 'ab']));

        // Site üyeliğinin (5.x) tabloları: paket kalktı, güncellenen sitede yerinde durur (K43).
        LegacyMembers::create();
        // Eski kurum: taşınmış üye kişiye, taşınmamış atlanır; süresi dolmuş davet kopyalanmaz; ayar taşınır.
        [$ayse] = $this->person('ayse');
        $migration = require dirname(__DIR__).'/database/migrations/2026_12_10_000400_create_orgs_tables.php';
        $migration->down();
        $now = Clock::now();
        $old = DB::table('member_orgs')->insertGetId(['name' => 'Eski Oda', 'slug' => 'eski-oda', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        foreach (['eski-ayse', 'tasinmamis'] as $i => $name) {
            $member = DB::table('members')->insertGetId(['name' => $name, 'email' => "{$name}@ornek.test", 'created_at' => $now, 'updated_at' => $now]);
            if ($i === 0) {
                DB::table('member_moves')->insert(['member_id' => $member, 'user_id' => $ayse->id, 'how' => 'merged', 'created_at' => $now]);
            }
            DB::table('member_org_members')->insert(['org_id' => $old, 'member_id' => $member, 'role' => $i === 0 ? 'owner' : 'member', 'title' => '', 'created_at' => $now]);
        }
        foreach (['+1 day' => 'a', '-1 day' => 'b'] as $when => $hash) {
            DB::table('member_org_invites')->insert(['org_id' => $old, 'email' => "{$hash}@ornek.test", 'role' => 'member', 'title' => '', 'token_hash' => str_repeat($hash, 64), 'created_at' => $now, 'expires_at' => Clock::later($when)]);
        }
        DB::table('settings')->where('setting_key', Orgs::SETTING)->delete();
        DB::table('settings')->insert(['setting_key' => 'members.orgs', 'scope' => 'global', 'value' => 'members', 'updated_at' => $now]);
        $migration->up();
        SettingsService::instance()->flush();

        $org = (int) DB::table('orgs')->where('slug', 'eski-oda')->value('id');
        $this->assertSame('owner', Orgs::role($org, (int) $ayse->id));
        $this->assertSame(1, DB::table('org_members')->where('org_id', $org)->count());
        $this->assertSame(['a@ornek.test'], DB::table('org_invites')->pluck('email')->all());
        $this->assertSame('members', Orgs::mode());
    }

    private function userIdOf(string $username): int
    {
        return (int) User::query()->where('username', $username)->value('id');
    }
}
