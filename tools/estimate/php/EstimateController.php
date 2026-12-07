<?php

namespace Kodmob\Estimate;

use App\Core\Activity\Activity;
use App\Core\Content\Locales;
use App\Core\Http\Controller;
use App\Core\Support\Paths;
use App\Modules\Site\Render\Router;
use Illuminate\Http\Request;

/**
 * Teklif hesaplayıcının uçları (php/routes.php).
 *
 *   GET /estimate          (herkese açık) sitedeki bloğun fiyatları, süreleri, gizlenen seçenekleri
 *   GET /admin/estimate    { value, defaults, labels: { types, designs, features }, url } (km_manage_estimate)
 *   PUT /admin/estimate    { value } → { value }
 */
final class EstimateController extends Controller
{
    public function show(): array
    {
        return EstimateConfig::get();
    }

    public function admin(): array
    {
        $locale = Locales::default();

        return [
            'value' => EstimateConfig::get(),
            'defaults' => EstimateConfig::DEFAULTS,
            'labels' => self::labels($locale),
            'url' => Router::load(Paths::siteRoot())->url('estimate', $locale),
        ];
    }

    public function save(Request $request): array
    {
        Activity::with(['fields' => []]);

        return ['value' => EstimateConfig::save((array) ($this->input($request)['value'] ?? []))];
    }

    /**
     * Seçeneklerin adları, paketin sözlüğünden (bloğun varsayılan satırları; sitede blokta değiştirilebilir). Dilin
     * sözlüğü yoksa Türkçe, adı yoksa anahtarın kendisi.
     *
     * @return array{types:array<string,string>,designs:array<string,string>,features:array<string,string>}
     */
    public static function labels(string $locale): array
    {
        $read = static function (string $lang): array {
            $file = dirname(__DIR__).'/i18n/'.$lang.'.json';
            $rows = is_file($file) ? (array) (json_decode((string) file_get_contents($file), true)['block'] ?? []) : [];

            return array_map(static fn ($list) => array_column(array_filter((array) $list, 'is_array'), 'label', 'key'), $rows);
        };
        $dict = $read($locale);
        $fallback = $read('tr');
        $d = EstimateConfig::DEFAULTS;
        $groups = ['types' => array_keys($d['weeks']), 'designs' => array_keys($d['design']), 'features' => array_keys($d['featureWeeks'])];
        $labels = [];
        foreach ($groups as $group => $keys) {
            foreach ($keys as $key) {
                $labels[$group][$key] = (string) ($dict[$group][$key] ?? $fallback[$group][$key] ?? $key);
            }
        }

        return $labels;
    }
}
