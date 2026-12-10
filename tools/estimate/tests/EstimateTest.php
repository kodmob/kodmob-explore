<?php

namespace Kodmob\Estimate\Tests;

use App\Core\Security\Capability;
use App\Core\Support\Options;
use App\Core\Support\PanelUrl;
use App\Core\Support\Paths;
use App\Modules\Content\Backup;
use App\Modules\History\SubjectLinks;
use App\Modules\Site\Blocks\BlockLibrary;
use App\Modules\Site\Render\ModulePages;
use App\Modules\Site\Render\Router;
use App\Modules\Site\Render\SitePage;
use Kodmob\Estimate\EstimateConfig;
use Kodmob\Estimate\EstimateModule;
use Tests\TestCase;

/**
 * Teklif hesaplayıcı paketi (`estimate`): herkese açık fiyat ucu, panelin fiyat uçları (doğrulama), yetki ve rol,
 * panel sayfası, site sayfası ve bloğu, yedekteki parçası, İşlem Geçmişi bağlantısı.
 */
class EstimateTest extends TestCase
{
    public function test_public_prices_and_admin_save(): void
    {
        $this->getJson('/v1/estimate')->assertOk()->assertJsonPath('prices.TRY.types.corporate', [60000, 120000])->assertJsonPath('off.types', []);

        $h = $this->admin();
        $admin = $this->getJson('/v1/admin/estimate', $h)->assertOk()->json();
        $this->assertSame('Kurumsal web sitesi', $admin['labels']['types']['corporate']);
        $this->assertSame('Size özel tasarım', $admin['labels']['designs']['custom']);
        $this->assertSame(EstimateConfig::DEFAULTS, $admin['defaults']);

        $this->putJson('/v1/admin/estimate', ['value' => ['prices' => ['TRY' => ['types' => ['landing' => [9, 1]]]]]], $h)
            ->assertStatus(422)->assertJsonStructure(['details' => ['fields' => ['prices.TRY.types.landing']]]);
        $this->putJson('/v1/admin/estimate', ['value' => ['off' => ['types' => array_keys(EstimateConfig::DEFAULTS['weeks'])]]], $h)
            ->assertStatus(422)->assertJsonStructure(['details' => ['fields' => ['off.types']]]);
        $this->putJson('/v1/admin/estimate', ['value' => ['prices' => ['TRY' => ['types' => ['landing' => [1000, 2000]]]], 'off' => ['types' => ['ai', 'yok']]]], $h)
            ->assertOk()->assertJsonPath('value.prices.TRY.types.landing', [1000, 2000]);

        // Ziyaretçi kaydedileni görür; bilinmeyen anahtar atılır.
        $this->getJson('/v1/estimate')->assertOk()->assertJsonPath('prices.TRY.types.landing', [1000, 2000])->assertJsonPath('off.types', ['ai']);
        $this->getJson('/v1/admin/estimate', $this->as('editor'))->assertForbidden();
    }

    public function test_capability_role_and_panel_page(): void
    {
        $this->assertContains(EstimateModule::MANAGE, Capability::keys());
        $this->assertContains(EstimateModule::MANAGE, $this->getJson('/v1/me', $this->as('sales'))->json('capabilities'));
        $this->assertSame('/yonetim/teklif-hesaplayici', PanelUrl::to('estimate'));

        $page = collect($this->getJson('/v1/extensions')->assertOk()->json('pages'))->firstWhere('key', 'estimate');
        $this->assertSame(['teklif-hesaplayici', 'content', EstimateModule::MANAGE], [$page['path'], $page['section'], $page['can']]);

        // Fiyat değişikliği İşlem Geçmişi'nde paketin sayfasına bağlanır.
        $this->assertSame(['Teklif hesaplayıcı', '/yonetim/teklif-hesaplayici'], array_values(array_intersect_key(SubjectLinks::of('estimate', 0, ''), ['type_label' => 1, 'url' => 1])));
    }

    public function test_site_page_and_block(): void
    {
        $block = BlockLibrary::block('estimate');
        $this->assertNotNull($block, 'hesaplayıcı bloğu sayfa düzenleyicide');
        $this->assertSame(['estimate', 'route:contact', 'auto'], [$block['module'], $block['defaults']['data']['contactUrl'], $block['defaults']['data']['currency']]);
        $this->assertSame(['landing', 'Tanıtım sayfası', false], array_values($block['defaults']['i18n']['tr']['types'][0]));
        $this->assertSame('Corporate website', $block['defaults']['i18n']['en']['types'][1]['label']);

        ModulePages::sync();
        $router = Router::load(Paths::siteRoot(), storage_path('framework/i18n/config.json'));
        $match = $router->match('/teklif-hesapla/');
        $this->assertSame(['estimate', 'estimate'], [$match['route']['name'], $match['route']['module']]);
        [$status, $html] = (new SitePage($router))->render($match, '/teklif-hesapla/');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-testid="estimate-page"', $html);
        $this->assertStringContainsString('data-km-block="estimate"', $html);
        // Test sitesinde iletişim sayfası yok: düğme de yok (sonuç taşınacak yer yok).
        $this->assertStringContainsString('data-contact=""', $html);
        $this->assertStringNotContainsString('km-estimate-cta', $html);
        $this->assertStringContainsString('value="corporate" checked', $html);
        $this->assertStringContainsString('Kurumsal web sitesi', $html);
    }

    public function test_prices_travel_with_the_backup(): void
    {
        $part = Backup::parts()['estimate'] ?? null;
        $this->assertNotNull($part);
        $this->assertSame([[], [EstimateConfig::OPTION]], [$part->tables, $part->options]);
        $this->assertFalse($part->transferable());

        $saved = EstimateConfig::save(['prices' => ['EUR' => ['round' => 500]]]);
        $backup = json_decode((string) json_encode((new Backup)->export(false)), true);
        $this->assertSame($saved, $backup['records']['estimate']['options'][EstimateConfig::OPTION]);

        Options::set(EstimateConfig::OPTION, ['prices' => ['EUR' => ['round' => 50]]]);
        (new Backup)->import($backup);
        $this->assertSame(500, EstimateConfig::get()['prices']['EUR']['round']);
    }
}
