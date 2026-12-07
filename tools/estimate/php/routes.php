<?php

/*
 * Teklif hesaplayıcının uçları: /api/v1 altında; modül bu projede kapalıyken 404 (`module:estimate`).
 *
 * - Ziyaretçi: `GET /estimate` bloğun fiyatları (sitede zaten görünen bilgi; gerekçe tanımın `public`'inde).
 * - Panel: `GET|PUT /admin/estimate` fiyatlar (`km_manage_estimate`).
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Estimate\EstimateController;
use Kodmob\Estimate\EstimateModule;

Route::get('estimate', [EstimateController::class, 'show'])->middleware('throttle:60,1');

Route::middleware(['auth.jwt', 'two_factor', 'activity', 'cap:km_access_panel', 'cap:'.EstimateModule::MANAGE])->group(function () {
    Route::get('admin/estimate', [EstimateController::class, 'admin']);
    Route::put('admin/estimate', [EstimateController::class, 'save'])->name('estimate.updated');
});
