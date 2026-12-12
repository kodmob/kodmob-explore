<?php

namespace Kodmob\Briefs\Tests;

use App\Core\Mail\SiteMail;
use App\Core\Security\Roles;
use App\Core\Support\Clock;
use App\Core\Support\PanelUrl;
use App\Core\Support\SiteManifest;
use App\Modules\Account\AppUrl;
use App\Modules\Auth\Models\User;
use App\Modules\Jarvis\Skills\SkillRegistry;
use App\Modules\Notifications\NotificationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Talepler paketinin çatıya bağlandığı yerler (kancalar): yetki, Jarvis'in site özeti, genel bakış kartı, e-posta
 * şablonu, panel adresi, Genel Sil, arama, sözlük, kişisel yedek, ayarın yeri. Çatının kendi testleri bunları
 * paketsiz sınar; paketin katkısı burada.
 */
class BriefsIntegrationTest extends TestCase
{
    private function submit(array $data = []): int
    {
        return (int) $this->postJson('/v1/briefs', $data + [
            'name' => 'Ayşe Deneme', 'email' => 'ayse@example.com', 'services' => ['web'],
            'message' => 'Kurumsal web sitesi için teklif almak istiyoruz, teşekkürler.', 'consent' => true, 'locale' => 'tr',
            'started_at' => (time() - 60) * 1000,
        ])->assertCreated()->json('id');
    }

    public function test_author_cannot_read_briefs(): void
    {
        $this->admin();
        $this->getJson('/v1/briefs', $this->as('author'))->assertForbidden();
    }

    public function test_site_overview_tool_runs_for_a_user_and_without_one(): void
    {
        $this->admin();
        $this->submit();
        Auth::setUser(User::query()->where('username', 'yonetici')->firstOrFail());
        $out = SkillRegistry::get('site_overview')->run([]);
        $this->assertArrayHasKey('projects', $out['counts']);
        $this->assertSame(1, $out['briefs']['new']);
        $this->assertSame(['id', 'date', 'services', 'budget', 'status'], array_keys($out['briefs']['latest'][0]), 'kişisel veri yapay zekâya gitmez');

        // Zamanlanmış işte kullanıcı yok: araç yine çalışır, talepler gösterilmez.
        Auth::forgetUser();
        $this->assertSame(0, SkillRegistry::get('site_overview')->run([])['briefs']['new']);
    }

    public function test_dashboard_card_follows_permissions(): void
    {
        $admin = $this->admin();
        (new NotificationService)->create($this->userId('yonetici'), 'brief.received', 'Yeni talep: Ayşe');
        $this->assertContains('briefs', array_column($this->getJson('/v1/admin/dashboard?surface=app', $admin)->assertOk()->json('widgets'), 'key'));
        // Yazar talepleri görmez: kart da yok (kişisel veri).
        $this->assertNotContains('briefs', array_column($this->getJson('/v1/admin/dashboard?surface=app', $this->as('author'))->json('widgets') ?? [], 'key'));
        $this->putJson('/v1/me/dashboard?surface=app', ['items' => [['key' => 'briefs', 'size' => 'lg']]], $admin)->assertOk()->assertJsonPath('layout.0.key', 'briefs');
    }

    public function test_brief_mails_use_the_site_template(): void
    {
        Mail::fake();
        $this->admin();
        $this->submit(['locale' => 'en']);

        Mail::assertSent(SiteMail::class, fn (SiteMail $m) => $m->hasTo('yonetici@kodmob.test') && $m->hasReplyTo('ayse@example.com')
            && str_contains($m->subjectLine, 'Yeni talep: Ayşe Deneme · Web Sitesi') && $m->action['url'] !== '');
        Mail::assertSent(SiteMail::class, fn (SiteMail $m) => $m->hasTo('ayse@example.com') && $m->subjectLine === 'We received your request · Kodmob'
            && $m->lines[0] === 'Hi Ayşe Deneme,' && $m->mailLocale === 'en');
        $this->assertSame(2, DB::table('mail_log')->where('status', 'sent')->count());
    }

    public function test_panel_url_and_role_menu(): void
    {
        PanelUrl::flush();
        $this->assertSame('https://kodmob.test/yonetim/talepler/12', PanelUrl::absolute('briefs', ['id' => 12]));
        // 6.0 (5a): bağlantılar app'in Talepler sayfasına.
        $this->assertSame('https://kodmob.test/app/talepler/12', AppUrl::absolute('briefs', id: 12));
        $this->putJson('/v1/roles/sales/menu', ['groups' => [['label' => 'Satış', 'items' => ['#/briefs', 'domains', 'briefs']]]], $this->admin())
            ->assertOk()->assertJsonPath('menu.0.items', ['briefs', 'domains']);
    }

    public function test_brief_delete_is_permanent(): void
    {
        $admin = $this->admin();
        $id = $this->submit();
        $this->getJson("/v1/records/plan?type=brief&id=$id", $admin)->assertOk()->assertJsonPath('permanent', true);
        $this->postJson('/v1/records/hide', ['type' => 'brief', 'id' => $id], $this->as('sales'))->assertForbidden();
        $this->postJson('/v1/records/hide', ['type' => 'brief', 'id' => $id], $admin)->assertOk()->assertJsonPath('permanent', true);
        $this->assertSame(0, DB::table('briefs')->count());
        $this->postJson('/v1/records/restore', ['type' => 'brief', 'id' => $id], $admin)->assertStatus(409);
    }

    public function test_app_work_page_needs_no_panel_access(): void
    {
        // Kodmob 6.0 (K81–K83): sayfa app'te de açılır; uçlar yönetime giriş yetkisi istemez, her biri kendi yetkisini.
        $id = $this->submit();
        DB::table('roles')->insert(['slug' => 'talep-masasi', 'label' => 'Talep masası', 'caps' => json_encode(['km_view_briefs', 'km_manage_briefs', 'km_delete_briefs']), 'created_at' => Clock::now()]);
        Roles::forget();
        $desk = $this->as('talep-masasi', 'masa');
        $this->getJson('/v1/admin/overview', $desk)->assertForbidden();
        $this->getJson('/v1/briefs', $desk)->assertOk()->assertJsonPath('items.0.id', $id);
        $this->getJson("/v1/admin/briefs/$id", $desk)->assertOk();
        $this->postJson("/v1/admin/briefs/$id/status", ['status' => 'read'], $desk)->assertOk();
        $this->getJson("/v1/records/plan?type=brief&id=$id", $desk)->assertOk();
        $this->postJson('/v1/records/hide', ['type' => 'brief', 'id' => $id], $desk)->assertOk();
        $page = collect($this->getJson('/v1/extensions')->json('pages'))->firstWhere('key', 'briefs');
        $this->assertSame('app', $page['surface']);
    }

    public function test_briefs_are_found_by_permission(): void
    {
        $admin = $this->admin();
        DB::table('briefs')->insert(['locale' => 'tr', 'name' => 'Ayşe Zeytinci', 'email' => 'ayse@example.com', 'services' => '[]', 'message' => 'Merhaba', 'status' => 'new', 'ip_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $groups = collect($this->getJson('/v1/search?q=zeytin', $admin)->assertOk()->json('groups'))->keyBy('key');
        $this->assertSame(['Yeni', 'ayse@example.com'], [$groups['briefs']['items'][0]['badge'], $groups['briefs']['items'][0]['subtitle']]);
        $this->assertContains('briefs', collect($this->getJson('/v1/search?q=zeytin', $this->as('editor'))->json('groups'))->pluck('key')->all());
        $this->assertNotContains('briefs', collect($this->getJson('/v1/search?q=zeytin', $this->as('author'))->json('groups'))->pluck('key')->all());
    }

    public function test_services_come_from_the_build_vocabulary(): void
    {
        $this->assertSame(['web', 'mobile', 'ecommerce', 'ai', 'custom', 'consulting', 'other'], array_keys(SiteManifest::vocab('briefServices')));
        $h = $this->admin();
        $this->submit(['services' => ['web', 'uydurma']]);
        $this->assertSame(['web'], json_decode((string) DB::table('briefs')->value('services'), true), 'sözlükte olmayan hizmet düşer');
        $this->getJson('/v1/admin/briefs', $h)->assertJsonPath('items.0.service_labels', ['Web Sitesi']);
    }

    public function test_briefs_are_personal_in_backups(): void
    {
        $h = $this->admin();
        $now = Clock::now();
        DB::table('briefs')->insert(['locale' => 'tr', 'name' => 'Ali', 'email' => 'ali@ornek.test', 'services' => '[]', 'message' => 'Merhaba', 'ip_hash' => str_repeat('a', 64), 'created_at' => $now, 'updated_at' => $now]);
        $this->assertContains('Talepler (iletişim ve teklif formları)', $this->getJson('/v1/admin/backups', $h)->assertOk()->json('personal'));
        $this->assertArrayNotHasKey('briefs', (array) $this->getJson('/v1/admin/backup', $h)->assertOk()->json('records'));
        $full = $this->getJson('/v1/admin/backup?personal=1', $h)->assertOk()->json();
        $this->assertSame(1, $full['records']['briefs']['count']);

        DB::table('briefs')->delete();
        $this->postJson('/v1/admin/backup', $full + ['personal' => true], $h)->assertOk()->assertJsonPath('counts.briefs', 1);
        $this->assertSame(['ali@ornek.test'], DB::table('briefs')->pluck('email')->all());
    }

    public function test_notify_setting_lives_in_project_settings(): void
    {
        $scopes = collect($this->getJson('/v1/settings', $this->admin())->assertOk()->json('items'))->pluck('scope', 'key');
        $this->assertSame('project', $scopes['brief.notify_email']);
    }
}
