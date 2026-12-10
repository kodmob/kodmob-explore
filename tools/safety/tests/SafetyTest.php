<?php

namespace Kodmob\Safety\Tests;

use App\Core\Security\Roles;
use App\Core\Support\Clock;
use App\Modules\Account\AccountErasure;
use App\Modules\Account\AppUrl;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\TokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Kodmob\Safety\Blocks;
use Kodmob\Safety\Reports;
use Tests\Support\LegacyMembers;
use Tests\TestCase;

/**
 * Engelleme ve şikâyet paketi (6.0 aşama 3g3): kişinin engeli (Üye de), şikâyet ve yönetimin kararı (gerek yok,
 * içeriği kaldır, kişiyi kapat; yönetime girebilen kapatılmaz), kişinin verisi ve hesap silme, app sayfası (Hesabım'ın
 * sekmesi), Site üyeliğinin engel ve şikâyetlerinin kopyalanması.
 */
class SafetyTest extends TestCase
{
    private const ENV = 'blog,briefs,safety';

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
    }

    /** @return array{0:User,1:array<string,string>} Üye ve oturumu */
    private function person(string $username, string $role = Roles::MEMBER): array
    {
        $user = User::query()->create([
            'username' => $username, 'email' => $username.'@ornek.test', 'display_name' => ucfirst($username), 'password' => 'gizli-sifre-123',
            'role' => $role, 'status' => User::ACTIVE, 'email_verified_at' => now(),
        ]);
        $token = app(TokenService::class)->issue($user, Request::create('/'))['token'];

        return [$user, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']];
    }

    public function test_blocks(): void
    {
        [$ayse, $h1] = $this->person('ayse');
        [$ali] = $this->person('ali');

        $this->postJson('/v1/blocks', ['username' => '@ALI'], $h1)->assertOk()->assertJsonPath('items.0.username', 'ali')->assertJsonPath('items.0.name', 'Ali');
        $this->postJson('/v1/blocks', ['username' => 'ali'], $h1)->assertOk()->assertJsonCount(1, 'items');
        $this->postJson('/v1/blocks', ['username' => 'ayse'], $h1)->assertStatus(422)->assertJsonPath('details.fields.username', 'Kendinizi engelleyemezsiniz.');
        $this->postJson('/v1/blocks', ['username' => 'yok'], $h1)->assertNotFound()->assertJsonPath('code', 'km_user_not_found');
        $this->getJson('/v1/blocks')->assertUnauthorized();
        $this->assertTrue(Blocks::between((int) $ali->id, (int) $ayse->id));
        $this->assertTrue(Blocks::blocked((int) $ayse->id, (int) $ali->id));
        $this->assertFalse(Blocks::blocked((int) $ali->id, (int) $ayse->id));

        // Kişinin verisinde engelledikleri; hesabı silinince engeller gider.
        $this->assertSame('ali', $this->getJson('/v1/me/export', $h1)->assertOk()->json('modules.blocked.0.username'));
        $this->deleteJson('/v1/blocks/ali', [], $h1)->assertOk()->assertJsonPath('items', []);
        $this->postJson('/v1/blocks', ['username' => 'ali'], $h1)->assertOk();
        AccountErasure::purge($ali);
        $this->assertSame(0, DB::table('safety_blocks')->count());
        $this->getJson('/v1/blocks', $h1)->assertOk()->assertJsonPath('items', []);
    }

    public function test_reports_and_moderation(): void
    {
        [$ayse, $h1] = $this->person('ayse');
        [$ali, $h2] = $this->person('ali');
        [, $h3] = $this->person('yazar', 'author');
        // Şikâyet yetkisi olanlara yönetimin zilinde bildirim gider: önce yönetici olsun.
        $admin = $this->admin();
        $removed = [];
        Reports::subject('note', 'Not', static fn (int $id, int $reporter) => $id === 7 ? ['excerpt' => 'kaba bir not', 'target' => (int) User::query()->where('username', 'ali')->value('id')] : null,
            static function (int $id) use (&$removed) {
                $removed[] = $id;
            });

        // Profil kullanıcı adıyla; aynı konuya ikinci şikâyet aynı kayıt; kendini ve görünmeyeni şikâyet edemez.
        $profile = (int) $this->postJson('/v1/reports', ['type' => 'user', 'username' => '@ali', 'reason' => 'abuse', 'note' => 'sürekli yazıyor'], $h1)->assertCreated()->json('id');
        $this->postJson('/v1/reports', ['type' => 'user', 'id' => $ali->id, 'reason' => 'spam'], $h1)->assertCreated()->assertJsonPath('id', $profile);
        $this->postJson('/v1/reports', ['type' => 'user', 'username' => 'ayse', 'reason' => 'spam'], $h1)->assertStatus(422);
        $this->postJson('/v1/reports', ['type' => 'note', 'id' => 8, 'reason' => 'spam'], $h1)->assertNotFound()->assertJsonPath('code', 'km_report_not_found');
        $this->postJson('/v1/reports', ['type' => 'yok', 'id' => 7, 'reason' => 'spam'], $h1)->assertStatus(422);
        $this->postJson('/v1/reports', ['type' => 'note', 'id' => 7, 'reason' => 'neden'], $h1)->assertStatus(422);
        $note = (int) $this->postJson('/v1/reports', ['type' => 'note', 'id' => 7, 'reason' => 'inappropriate'], $h1)->assertCreated()->json('id');
        $this->postJson('/v1/reports', ['type' => 'note', 'id' => 7, 'reason' => 'abuse'], $h3)->assertCreated();
        $this->assertGreaterThan(0, DB::table('notifications')->where('type', 'safety.report')->where('surface', 'manage')->count());

        // Yönetim: liste ve karar; Üye ve yetkisiz yönetici göremez.
        $this->getJson('/v1/admin/reports', $h2)->assertForbidden();
        $this->getJson('/v1/admin/reports', $h3)->assertForbidden();
        $list = $this->getJson('/v1/admin/reports', $admin)->assertOk()->assertJsonPath('open', 3)->json('items');
        $row = collect($list)->firstWhere('id', $profile);
        $this->assertSame(['Profil', 'Ali (@ali)', 'Ali (@ali)', 'Ayse', 'sürekli yazıyor', false], [$row['type_label'], $row['excerpt'], $row['target'], $row['reporter'], $row['note'], $row['removable']]);
        $this->assertSame(1, collect($list)->firstWhere('id', $note)['others']);

        // İçeriği kaldır: aynı içeriğin öteki şikâyeti de kapanır.
        $this->postJson("/v1/admin/reports/{$note}", ['action' => 'remove'], $admin)->assertOk()->assertJsonPath('open', 1);
        $this->assertSame([7], $removed);
        $this->postJson("/v1/admin/reports/{$profile}", ['action' => 'remove'], $admin)->assertStatus(422);

        // Kişiyi kapat: pasif, oturumları kapanır; yönetime girebilen buradan kapatılmaz.
        $this->postJson("/v1/admin/reports/{$profile}", ['action' => 'disable'], $admin)->assertOk()->assertJsonPath('open', 0);
        $this->assertSame(User::PASSIVE, (string) $ali->fresh()->status);
        $this->assertSame(0, DB::table('refresh_tokens')->where('user_id', $ali->id)->count());
        $this->assertSame(2, DB::table('events')->where('event_type', 'member_reports.resolved')->count());
        $author = (int) $this->postJson('/v1/reports', ['type' => 'user', 'username' => 'yazar', 'reason' => 'spam'], $h1)->assertCreated()->json('id');
        $this->postJson("/v1/admin/reports/{$author}", ['action' => 'disable'], $admin)->assertStatus(422);
        $this->postJson("/v1/admin/reports/{$author}", ['action' => 'dismiss'], $admin)->assertOk();
        $this->assertSame('dismissed', DB::table('safety_reports')->where('id', $author)->value('status'));

        // Kişinin verisinde gönderdiği şikâyetler; hesabı silinince bağı ve açıklaması kalkar, metin kalır.
        $this->assertSame('abuse', $this->getJson('/v1/me/export', $h1)->assertOk()->json('modules.reports.0.reason'));
        AccountErasure::purge($ayse);
        $this->assertSame(0, DB::table('safety_reports')->whereNotNull('reporter_id')->where('reporter_id', $ayse->id)->count());
        $this->assertSame('', DB::table('safety_reports')->where('id', $profile)->value('note'));
        $this->assertStringContainsString('@ali', (string) DB::table('safety_reports')->where('id', $profile)->value('excerpt'));
    }

    public function test_app_page_and_copy_from_site_membership(): void
    {
        // App sayfası Hesabım'ın sekmesi (section: account).
        $page = collect($this->getJson('/v1/extensions')->assertOk()->json('app'))->firstWhere('key', 'safety');
        $this->assertSame(['tr' => 'hesabim/engellediklerim', 'en' => 'account/blocked'], $page['path']);
        $this->assertSame('account', $page['section']);
        $this->get('/v1/extensions/safety/app/safety.js')->assertOk();
        $this->assertSame('/app/hesabim/engellediklerim', AppUrl::to('safety', 'tr'));

        // Site üyeliğinin (5.x) tabloları: paket kalktı, güncellenen sitede yerinde durur (K43).
        LegacyMembers::create();
        // Eski engel ve şikâyet: taşınmış üye kişiye; taşınmamışın engeli atlanır, şikâyette bağı boş; profil şikâyeti
        // kişinin profiline, mesaj şikâyeti kimliğiyle.
        [$ayse] = $this->person('ayse');
        [$ali] = $this->person('ali');
        $migration = require dirname(__DIR__).'/database/migrations/2026_12_10_000500_create_safety_tables.php';
        $migration->down();
        $now = Clock::now();
        $member = [];
        foreach (['ayse' => $ayse->id, 'ali' => $ali->id, 'tasinmamis' => null] as $name => $userId) {
            $member[$name] = DB::table('members')->insertGetId(['name' => $name, 'email' => "eski-{$name}@ornek.test", 'created_at' => $now, 'updated_at' => $now]);
            if ($userId !== null) {
                DB::table('member_moves')->insert(['member_id' => $member[$name], 'user_id' => $userId, 'how' => 'merged', 'created_at' => $now]);
            }
        }
        DB::table('member_blocks')->insert([
            ['member_id' => $member['ayse'], 'blocked_id' => $member['ali'], 'created_at' => $now],
            ['member_id' => $member['ayse'], 'blocked_id' => $member['tasinmamis'], 'created_at' => $now],
        ]);
        $report = ['reason' => 'abuse', 'note' => '', 'excerpt' => 'metin', 'status' => 'open', 'action' => '', 'created_at' => $now];
        DB::table('member_reports')->insert([
            ['reporter_id' => $member['ayse'], 'target_id' => $member['ali'], 'subject_type' => 'member', 'subject_id' => $member['ali']] + $report,
            ['reporter_id' => $member['tasinmamis'], 'target_id' => $member['ali'], 'subject_type' => 'message', 'subject_id' => 42] + $report,
            ['reporter_id' => $member['ayse'], 'target_id' => $member['tasinmamis'], 'subject_type' => 'member', 'subject_id' => $member['tasinmamis']] + $report,
        ]);
        // Projede şikâyetlere bakan rol yeni yetkiyi de alır.
        DB::table('roles')->insert(['slug' => 'moderator', 'label' => 'Moderatör', 'caps' => json_encode(['km_access_panel', 'km_moderate_members']), 'created_at' => $now]);
        $migration->up();
        $this->assertContains('km_moderate_reports', json_decode((string) DB::table('roles')->where('slug', 'moderator')->value('caps'), true));

        $this->assertTrue(Blocks::blocked((int) $ayse->id, (int) $ali->id));
        $this->assertSame(1, DB::table('safety_blocks')->count());
        $this->assertSame([['user', (int) $ali->id, (int) $ayse->id], ['message', 42, null]],
            DB::table('safety_reports')->orderBy('id')->get()->map(static fn ($r) => [$r->subject_type, (int) $r->subject_id, $r->reporter_id === null ? null : (int) $r->reporter_id])->all());
    }
}
