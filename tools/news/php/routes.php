<?php

/*
 * Haber kaynaklarının uçları: /api/v1 altında yüklenir; modül bu projede kapalıyken 404 (`module:news`).
 * Yalnızca panel (`km_manage_news`); yazma rotalarının adı modülün events()'inde (İşlem Geçmişi).
 */

use Illuminate\Support\Facades\Route;
use Kodmob\News\Http\NewsAdminController;
use Kodmob\News\NewsModule;

Route::middleware(['auth.jwt', 'two_factor', 'activity', 'cap:km_access_panel', 'cap:'.NewsModule::MANAGE])->prefix('admin/news')->group(function () {
    Route::get('sources', [NewsAdminController::class, 'index'])->middleware('bounded');
    Route::post('sources', [NewsAdminController::class, 'store'])->name('news.source_added');
    Route::put('sources/{id}', [NewsAdminController::class, 'update'])->whereNumber('id')->name('news.source_saved');
    Route::delete('sources/{id}', [NewsAdminController::class, 'destroy'])->whereNumber('id')->name('news.source_deleted');
    Route::post('sources/{id}/pause', [NewsAdminController::class, 'pause'])->whereNumber('id')->name('news.source_paused');
    Route::post('sources/{id}/fetch', [NewsAdminController::class, 'fetch'])->whereNumber('id')->middleware('throttle:20,1')->name('news.fetched');
    Route::post('sources/{id}/delete-posts', [NewsAdminController::class, 'deletePosts'])->whereNumber('id')->name('news.posts_deleted');
    // Önizleme kaydetmez: işlem geçmişine yazılmaz.
    Route::post('test', [NewsAdminController::class, 'test'])->middleware('throttle:30,1')->defaults('activity', false);
    Route::delete('runs', [NewsAdminController::class, 'clearRuns'])->name('news.log_cleared');
});
