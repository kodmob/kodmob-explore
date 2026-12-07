<?php

namespace Kodmob\Estimate;

use App\Core\Activity\EventGroups;
use App\Core\Database\BackupPart;
use App\Core\Hooks\Boots;
use App\Core\Hooks\ProvidesBackup;
use App\Core\Hooks\ProvidesCapabilities;
use App\Core\Hooks\ProvidesEvents;
use App\Core\Module;

/**
 * Teklif hesaplayıcı (Kodmob paketi `estimate`): sitedeki hesaplayıcı (blok `estimate`, sayfası `estimate`) ve paneldeki
 * fiyatları. Fiyatlar `estimate` seçeneğinde (EstimateConfig); site bloğu onları herkese açık uçtan okur
 * (`GET /estimate`), panel `km_manage_estimate` ile düzenler. Yedekte kendi parçasıyla (tablo yok, seçenek).
 */
final class EstimateModule extends Module implements Boots, ProvidesBackup, ProvidesCapabilities, ProvidesEvents
{
    public const MANAGE = 'km_manage_estimate';

    public function capabilities(): array
    {
        return [self::MANAGE => ['label' => 'Teklif hesaplayıcı fiyatlarını düzenleme', 'group' => 'Site', 'roles' => ['sales']]];
    }

    public function events(): array
    {
        return ['estimate.updated' => ['Teklif fiyatları değişti', 'primary']];
    }

    public function backup(): array
    {
        return [new BackupPart('estimate', 'Teklif hesaplayıcı fiyatları', [], options: [EstimateConfig::OPTION])];
    }

    public function boot(): void
    {
        EventGroups::define('estimate', 'Teklif hesaplayıcı', ['estimate.'], [self::MANAGE]);
    }
}
