<?php

namespace Kodmob\Commerce\Tests;

use App\Core\Content\PageCache;
use App\Core\ModuleState;
use App\Core\Settings\SettingsService;
use App\Core\Support\Paths;
use App\Modules\Site\Render\Router;
use App\Modules\Site\Render\SitePage;
use App\Modules\Site\SiteModule;
use Kodmob\Commerce\CommerceModule;
use Tests\TestCase;

/**
 * Mağaza paketinin yasal belgeleri (paketin legal/'ı; derlemesiz, sunucu çalışma anında katar): kendi belgeleri
 * (mesafeli satış, teslimat…) Alışveriş grubunda, gizlilik politikasına paragrafı, şablonda Mağaza'nın ayarları;
 * paket kapalıyken hepsi kalkar.
 */
class CommerceLegalTest extends TestCase
{
    private function render(string $path): array
    {
        $router = Router::load(Paths::siteRoot());
        $match = $router->match($path);

        return $match['kind'] === 'page' ? (new SitePage($router))->render($match, $path) : [0, ''];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $s = SettingsService::instance();
        $s->set(SiteModule::LEGAL_NAME, 'Ayşe Yılmaz & Ortakları');
        $s->set(SiteModule::LEGAL_EMAIL, 'kvkk@ornek.test');
        $s->set(CommerceModule::SHIPPING_FEE, 50.0);
        $s->set(CommerceModule::BANK_ENABLED, true);
        $s->set(CommerceModule::BANK_IBAN, 'TR00 0000 0000 0000 0000 0000 00');
    }

    public function test_documents_group_and_privacy_paragraph_come_from_the_package(): void
    {
        [$status, $privacy] = $this->render('/yasal/gizlilik-politikasi/');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<h2 id="alisveris-yaptiginizda">Alışveriş yaptığınızda</h2>', $privacy);
        $this->assertStringContainsString('href="/yasal/musteri-aydinlatma-metni/"', $privacy);
        $this->assertStringContainsString('<a href="/yasal/mesafeli-satis-sozlesmesi/">Mesafeli satış sözleşmesi</a>', $privacy);

        [$status, $delivery] = $this->render('/yasal/teslimat-ve-kargo/');
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('/Kargo ücreti: [^<;]*50,00/u', $delivery);
        $this->assertStringNotContainsString('Kargo ücreti alınmaz.', $delivery);

        // Özet sayfası: paketin grubu (etiketi paketin legal.json'undan) genel belgelerden sonra.
        [, $hub] = $this->render('/yasal/');
        $this->assertStringContainsString('<h2>Alışveriş</h2>', $hub);
        $this->assertStringContainsString('data-legal="shopTerms"', $hub);
        $this->assertLessThan(strpos($hub, 'data-legal="shopTerms"'), strpos($hub, 'data-legal="privacy"'));

        // Paket kapalı: belgeleri 404, paragrafı ve grubu yok.
        ModuleState::set('commerce', false);
        PageCache::flush();
        $this->assertSame(404, $this->render('/yasal/mesafeli-satis-sozlesmesi/')[0]);
        $this->assertStringNotContainsString('Alışveriş yaptığınızda', $this->render('/yasal/gizlilik-politikasi/')[1]);
        $this->assertStringNotContainsString('<h2>Alışveriş</h2>', $this->render('/yasal/')[1]);
    }
}
