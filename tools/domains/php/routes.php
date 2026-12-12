<?php

/*
 * Domain arama'nın uçları: /api/v1/domains altında; modül bu projede kapalıyken 404 (`module:domains`). Hepsi panel
 * ucu, `km_use_domains` ister (Http/DomainsController'ın başında liste).
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Domains\DomainsModule;
use Kodmob\Domains\Http\DomainsController;

Route::middleware(['auth.jwt', 'two_factor', 'activity', 'cap:km_access_panel', 'cap:'.DomainsModule::USE])->prefix('domains')->group(function () {
    Route::post('tick', [DomainsController::class, 'tick'])->defaults('activity', false);
    Route::get('jobs', [DomainsController::class, 'jobs'])->middleware('paged');
    Route::get('jobs/{id}', [DomainsController::class, 'job'])->whereNumber('id');
    Route::post('jobs/{id}/{action}', [DomainsController::class, 'control'])->whereNumber('id')->where('action', 'pause|resume|cancel|retry|verify')->name('domains.job_controlled');
    Route::delete('jobs/{id}', [DomainsController::class, 'deleteJob'])->whereNumber('id')->name('domains.job_deleted');

    Route::get('options', [DomainsController::class, 'options']);
    Route::post('preview', [DomainsController::class, 'preview'])->defaults('activity', false);
    Route::post('scan', [DomainsController::class, 'scan'])->name('domains.scan_started');
    Route::post('check', [DomainsController::class, 'check'])->name('domains.checked');
    Route::get('/', [DomainsController::class, 'domains'])->middleware('paged:50');
    Route::get('export', [DomainsController::class, 'export']);
});
