<?php

/*
 * Engelleme ve şikâyet (/api/v1/blocks, /api/v1/reports, /api/v1/admin/reports). Kişinin uçları oturumu olan herkese
 * (Üye de; gerekçeler tanımın `public`'inde) ve İşlem Geçmişi'ne yazılmaz (Hesabım gibi). Yönetimin uçları
 * `km_moderate_reports` ile; karar işlem geçmişine (Site üyeliğinin olay adıyla: geçmiş kopmasın).
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Safety\AdminReportsController;
use Kodmob\Safety\SafetyController;

Route::middleware(['auth.jwt', 'two_factor', 'activity'])->group(function () {
    Route::get('blocks', [SafetyController::class, 'blocks'])->middleware(['throttle:60,1', 'bounded']);
    Route::post('blocks', [SafetyController::class, 'block'])->middleware('throttle:20,1')->defaults('activity', false);
    Route::delete('blocks/{username}', [SafetyController::class, 'unblock'])->where('username', '[a-zA-Z0-9._@-]{1,41}')->middleware('throttle:20,1')->defaults('activity', false);
    Route::post('reports', [SafetyController::class, 'report'])->middleware('throttle:10,1')->defaults('activity', false);
});

Route::middleware(['auth.jwt', 'two_factor', 'activity', 'cap:km_access_panel'])->prefix('admin/reports')->group(function () {
    Route::get('/', [AdminReportsController::class, 'index'])->middleware(['cap:km_moderate_reports', 'paged']);
    Route::post('{id}', [AdminReportsController::class, 'resolve'])->whereNumber('id')->middleware('cap:km_moderate_reports')->name('member_reports.resolved');
});
