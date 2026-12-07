<?php

namespace Kodmob\Maps;

use App\Core\Hooks\ProvidesCapabilities;
use App\Core\Hooks\ProvidesCsp;
use App\Core\Hooks\ProvidesSettings;
use App\Core\Module;
use App\Core\Security\Csp;
use App\Core\Settings\SettingDefinition;
use App\Core\Settings\SettingsService;
use Throwable;

/**
 * Harita (Kodmob paketi `maps`): altlık ayarları (harita, uydu), İçerik Güvenliği Politikasına altlıkların adresi
 * (`csp()`; ayar değişince politika yeniden yazılır), herkese açık ayar ucu (`GET /maps/config`; panelin ve sitenin
 * kmMap'i okur), panelde İş yönetimi › Harita araçları (dosya aç, koordinat dönüştür, ölçüm).
 * Harita ve dönüşüm tarayıcıda (çatının kmMap'i ve geo'su): sunucu yalnızca ayar verir.
 */
final class MapsModule extends Module implements ProvidesCapabilities, ProvidesCsp, ProvidesSettings
{
    public const USE = 'km_use_maps';

    public const BASE_URL = 'map.base_url';

    public const BASE_ATTRIBUTION = 'map.base_attribution';

    public const SATELLITE_URL = 'map.satellite_url';

    public const SATELLITE_ATTRIBUTION = 'map.satellite_attribution';

    public const OSM = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

    public function capabilities(): array
    {
        return [self::USE => ['label' => 'Harita araçlarını kullanma', 'group' => 'İş yönetimi', 'roles' => ['editor', 'author', 'sales']]];
    }

    public function settings(): array
    {
        return [
            new SettingDefinition(self::BASE_URL, 'string', self::OSM, 'Harita altlığı', 'Harita',
                'Döşeme adresi ({z}/{x}/{y}); yalnızca https. Varsayılan OpenStreetMap: yoğun kullanımda kendi döşeme sağlayıcınızı yazın.'),
            new SettingDefinition(self::BASE_ATTRIBUTION, 'string', '© OpenStreetMap katkıcıları', 'Harita altlığının atfı', 'Harita',
                'Haritanın köşesinde yazan kaynak bilgisi (sağlayıcının şartı).'),
            new SettingDefinition(self::SATELLITE_URL, 'string', '', 'Uydu altlığı', 'Harita',
                'İsteğe bağlı uydu / ortofoto döşeme adresi ({z}/{x}/{y}; https). Boşsa yalnızca harita altlığı. Sağlayıcının kullanım şartlarına uyun.'),
            new SettingDefinition(self::SATELLITE_ATTRIBUTION, 'string', '', 'Uydu altlığının atfı', 'Harita', 'Uydu altlığının kaynak bilgisi.'),
        ];
    }

    /** Altlıkların sunucusu görsel kaynağına (img-src) eklenir. */
    public function csp(): array
    {
        $sources = [];
        foreach (self::bases() as $base) {
            if ($origin = Csp::origin($base['url'])) {
                $sources[] = $origin;
            }
        }

        return $sources ? ['img-src' => array_values(array_unique($sources))] : [];
    }

    /** @return list<array{key:string,label:string,url:string,attribution:string,max_zoom:int}> geçerli altlıklar */
    public static function bases(): array
    {
        try {
            $s = SettingsService::instance();
            $list = [
                ['key' => 'map', 'label' => 'Harita', 'url' => (string) $s->get(self::BASE_URL), 'attribution' => (string) $s->get(self::BASE_ATTRIBUTION), 'max_zoom' => 19],
                ['key' => 'satellite', 'label' => 'Uydu', 'url' => (string) $s->get(self::SATELLITE_URL), 'attribution' => (string) $s->get(self::SATELLITE_ATTRIBUTION), 'max_zoom' => 20],
            ];
        } catch (Throwable) {
            // Kurulum öncesi (ayar tablosu yok): varsayılan altlık.
            $list = [['key' => 'map', 'label' => 'Harita', 'url' => self::OSM, 'attribution' => '© OpenStreetMap katkıcıları', 'max_zoom' => 19]];
        }

        return array_values(array_filter($list, static fn ($b) => self::validUrl($b['url'])));
    }

    /** Döşeme adresi: https, yer tutucular {z} {x} {y} (ve isteğe bağlı {s}, {r}). */
    public static function validUrl(string $url): bool
    {
        return Csp::origin($url) !== null && str_contains($url, '{z}') && str_contains($url, '{x}') && str_contains($url, '{y}')
            && ! preg_match('/[\s"\'<>]/', $url);
    }
}
