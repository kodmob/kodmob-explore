<?php

/*
 * Taleplerin uçları: /api/v1 altında; modül bu projede kapalıyken 404 (`module:briefs`).
 *
 * - Ziyaretçi: `POST /briefs` proje brifi / iletişim talebi (spam koruması serviste; gerekçe tanımın `public`'inde).
 * - Panel: liste, talep, durum, kalıcı silme (`km_view_briefs`, `km_manage_briefs`, `km_delete_briefs`). Sayfa app'te
 *   de açılır (Kodmob 6.0, K81–K83): yönetime giriş yetkisi aranmaz, her uç kendi yetkisini ister.
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Briefs\BriefsAdminController;
use Kodmob\Briefs\BriefsController;
use Kodmob\Briefs\BriefsModule;

Route::post('briefs', [BriefsController::class, 'store'])->middleware('throttle:20,1');

Route::middleware(['auth.jwt', 'two_factor', 'activity'])->group(function () {
    Route::get('briefs', [BriefsController::class, 'index'])->middleware(['cap:'.BriefsModule::VIEW, 'paged']);
    Route::post('briefs/{id}/status', [BriefsController::class, 'status'])->whereNumber('id')->middleware('cap:'.BriefsModule::MANAGE)->name('briefs.status_changed');

    Route::prefix('admin')->group(function () {
        Route::get('briefs', [BriefsAdminController::class, 'briefs'])->middleware(['cap:'.BriefsModule::VIEW, 'paged']);
        Route::get('briefs/{id}', [BriefsAdminController::class, 'brief'])->whereNumber('id')->middleware('cap:'.BriefsModule::VIEW);
        Route::post('briefs/{id}/status', [BriefsAdminController::class, 'briefStatus'])->whereNumber('id')->middleware('cap:'.BriefsModule::MANAGE);
        Route::delete('briefs/{id}', [BriefsAdminController::class, 'briefDelete'])->whereNumber('id')->middleware('cap:'.BriefsModule::DELETE);
    });
});
