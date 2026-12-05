<?php

namespace Kodmob\Maps\Tests;

use App\Core\Security\Csp;
use Tests\TestCase;

/**
 * Harita (paket `maps`): herkese açık ayar ucu (altlıklar), geçersiz altlık adresi atılır, altlığın sunucusu
 * İçerik Güvenliği Politikasına girer ve ayar kaydedilince politika yenilenir.
 */
class MapsTest extends TestCase
{
    private const ENV = 'blog,tasks,maps';

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
    }

    protected function tearDown(): void
    {
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
        parent::tearDown();
    }

    public function test_config_is_public_and_tiles_reach_the_policy(): void
    {
        $res = $this->getJson('/v1/maps/config')->assertOk()->json();
        $this->assertSame(['map'], array_column($res['bases'], 'key'), 'uydu ayarlanmadıysa yalnızca harita');
        $this->assertStringContainsString('tile.openstreetmap.org', $res['bases'][0]['url']);
        $this->assertContains('https://tile.openstreetmap.org', Csp::directives()['img-src']);

        $h = $this->admin();
        $this->putJson('/v1/settings', ['values' => [
            'map.satellite_url' => 'https://{s}.uydu.ornek.com/tiles/{z}/{x}/{y}.jpg',
            'map.satellite_attribution' => '© Örnek',
        ]], $h)->assertOk()->assertJsonPath('errors', []);
        $bases = $this->getJson('/v1/maps/config')->json('bases');
        $this->assertSame(['map', 'satellite'], array_column($bases, 'key'));
        $policy = json_decode((string) file_get_contents(Csp::file()), true)['policy'];
        $this->assertStringContainsString('https://*.uydu.ornek.com', $policy, 'ayar kaydedilince politika yenilendi');

        // Geçersiz adres (http, yer tutucusuz, tırnaklı) altlık olmaz, politikaya girmez.
        foreach (['http://uydu.ornek.com/{z}/{x}/{y}.png', 'https://uydu.ornek.com/tile.png', 'https://kotu.ornek.com/{z}/{x}/{y}.png"; script-src *'] as $bad) {
            $this->putJson('/v1/settings', ['values' => ['map.satellite_url' => $bad]], $h)->assertOk();
            $this->assertSame(['map'], array_column($this->getJson('/v1/maps/config')->json('bases'), 'key'), $bad);
        }
        $this->assertStringNotContainsString('kotu.ornek.com', json_decode((string) file_get_contents(Csp::file()), true)['policy']);
    }
}
