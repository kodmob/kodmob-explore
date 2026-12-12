<?php

namespace Kodmob\Domains\Tests;

use App\Core\Security\Capability;
use App\Core\Support\PanelUrl;
use App\Modules\Content\Backup;
use App\Modules\Jarvis\Assistant\SystemPrompt;
use App\Modules\Jarvis\Assistant\Transcript;
use App\Modules\Jarvis\Skills\SkillRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kodmob\Domains\DomainsModule;
use Tests\TestCase;

/**
 * Domain arama paketi (`domains`): uçları (/v1/domains), tabloları, yetkisi, panel sayfası, Genel bakış kartı, yedeği
 * ve Jarvis'e eklediği araçlar ile sohbetteki görünümleri. Ağa çıkan kontrol (DoH, RDAP) burada denenmez.
 */
class DomainsTest extends TestCase
{
    private function job(string $status = 'running', array $extra = []): int
    {
        return (int) DB::table('domain_jobs')->insertGetId($extra + [
            'kind' => 'domain_scan', 'title' => '2 harf .si', 'status' => $status, 'input' => '{}', 'state' => '{}',
            'total' => 676, 'processed' => 338, 'found' => 12, 'failed' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_endpoints_answer_without_network(): void
    {
        $h = $this->admin();
        $options = $this->getJson('/v1/domains/options', $h)->assertOk()->json();
        $this->assertNotEmpty($options['tlds']);
        $this->getJson('/v1/domains/jobs', $h)->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/v1/domains', $h)->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/v1/domains/options', $this->as('editor'))->assertForbidden();
        // Eski adresler (Jarvis altında) yok.
        $this->getJson('/v1/jarvis/domains/options', $h)->assertNotFound();
    }

    public function test_tables_capability_and_panel_page_belong_to_the_package(): void
    {
        $this->assertTrue(Schema::hasTable('domain_jobs') && Schema::hasTable('domain_results'));
        $this->assertFalse(Schema::hasTable('jarvis_jobs') || Schema::hasTable('jarvis_domains'));
        $this->assertContains(DomainsModule::USE, Capability::keys());
        $this->assertContains(DomainsModule::USE, $this->getJson('/v1/me', $this->as('sales'))->json('capabilities'));
        $this->assertSame('/yonetim/domain-arama/3', PanelUrl::to('domains', ['job' => 3]));

        $page = collect($this->getJson('/v1/extensions')->assertOk()->json('pages'))->firstWhere('key', 'domains');
        $this->assertSame(['domain-arama/:job?', 'inbox', DomainsModule::USE], [$page['path'], $page['section'], $page['can']]);

        $part = collect(Backup::parts())->first(static fn ($p) => $p->key === 'domains');
        $this->assertNotNull($part);
        $this->assertSame(['domain_jobs', 'domain_results'], $part->tables);
    }

    public function test_overview_lists_running_scans(): void
    {
        $id = $this->job();
        $this->job('done');
        $widget = collect($this->getJson('/v1/admin/dashboard', $this->admin())->assertOk()->json('widgets'))->firstWhere('key', 'domains');
        $this->assertSame('list', $widget['type']);
        $this->assertCount(1, $widget['data']['items']);
        $this->assertSame(['2 harf .si', '%50,0 · 12 boş / 338', ['Çalışıyor', 'primary'], ['job' => $id]], [
            $widget['data']['items'][0]['title'], $widget['data']['items'][0]['meta'], $widget['data']['items'][0]['badge'], $widget['data']['items'][0]['params'],
        ]);
    }

    public function test_tools_and_rules_are_added_to_jarvis(): void
    {
        foreach (['domain_check', 'domain_scan', 'domain_results', 'domain_job'] as $name) {
            $this->assertTrue(SkillRegistry::has($name), $name);
            $this->assertSame(DomainsModule::USE, SkillRegistry::capability($name));
        }
        $this->assertSame(Capability::VIEW_OVERVIEW, SkillRegistry::capability('site_overview'));
        $this->assertStringContainsString('Domain arama kuralları', SystemPrompt::blocks()[0]['text']);
    }

    public function test_chat_card_shows_the_job_and_found_names(): void
    {
        $id = $this->job('done');
        $result = ['id' => $id, 'kind' => 'domain_scan', 'title' => '2 harf .si', 'status' => 'done', 'progress' => 100, 'found' => 1,
            'found_names' => [['domain' => 'ab.si', 'status' => 'available', 'expires_at' => null], ['domain' => 'cd.si', 'status' => 'expiring', 'expires_at' => '2027-01-02']]];
        $messages = [
            ['id' => 1, 'role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'domain_job', 'input' => ['job_id' => $id]]], 'created_at' => '2026-12-07 10:00:00', 'meta' => []],
            ['id' => 2, 'role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't1', 'content' => json_encode($result)]], 'created_at' => '2026-12-07 10:00:01', 'meta' => []],
        ];
        $part = Transcript::build($messages)[0]['parts'][0];

        $this->assertSame('activity', $part['icon']);
        $this->assertSame("#{$id} · %100,0 · 1 boş", $part['view']['summary']);
        $this->assertSame(['label' => 'Bitti', 'tone' => 'success'], $part['view']['card']['badge']);
        $this->assertSame(['route' => 'domains', 'params' => ['job' => $id], 'label' => 'Sonuçlar'], $part['view']['card']['link']);
        $this->assertSame([
            ['text' => 'ab.si', 'badge' => ['label' => 'Boş', 'tone' => 'success']],
            ['text' => 'cd.si', 'meta' => 'bitiş 2027-01-02', 'badge' => ['label' => 'Düşüyor', 'tone' => 'warning']],
        ], $part['view']['rows']);
    }
}
