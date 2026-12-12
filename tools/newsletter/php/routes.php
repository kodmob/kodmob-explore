<?php

/*
 * Bülten'in uçları: /api/v1 altında yüklenir; modül bu projede kapalıyken 404 (`module:newsletter`).
 *
 * - Ziyaretçi: çift onaylı abonelik, onay ve abonelikten çıkma bağlantısı (herkese açık; gerekçeleri tanımın `public`'inde).
 * - Panel: aboneler ve bültenler (`km_manage_newsletter`); yazma rotalarının adı modülün events()'inde (İşlem Geçmişi).
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Newsletter\Http\NewsletterAdminController;
use Kodmob\Newsletter\Http\NewsletterController;
use Kodmob\Newsletter\NewsletterModule;

Route::prefix('newsletter')->group(function () {
    Route::post('/', [NewsletterController::class, 'subscribe'])->middleware('throttle:10,1');
    Route::post('confirm', [NewsletterController::class, 'confirm'])->middleware('throttle:30,1');
    Route::post('unsubscribe', [NewsletterController::class, 'unsubscribe'])->middleware('throttle:30,1');
});

Route::middleware(['auth.jwt', 'two_factor', 'activity', 'cap:km_access_panel', 'cap:'.NewsletterModule::MANAGE])->prefix('admin/newsletter')->group(function () {
    Route::get('subscribers', [NewsletterAdminController::class, 'subscribers'])->middleware('paged:25');
    Route::post('subscribers', [NewsletterAdminController::class, 'addSubscriber'])->middleware('throttle:30,1')->name('newsletter.subscriber_added');
    Route::delete('subscribers/{id}', [NewsletterAdminController::class, 'deleteSubscriber'])->whereNumber('id')->name('newsletter.subscriber_deleted');
    Route::get('campaigns', [NewsletterAdminController::class, 'campaigns'])->middleware('paged');
    Route::post('campaigns', [NewsletterAdminController::class, 'saveCampaign'])->name('newsletter.campaign_created');
    Route::put('campaigns/{id}', [NewsletterAdminController::class, 'saveCampaign'])->whereNumber('id')->name('newsletter.campaign_saved');
    Route::delete('campaigns/{id}', [NewsletterAdminController::class, 'deleteCampaign'])->whereNumber('id')->name('newsletter.campaign_deleted');
    Route::post('campaigns/{id}/test', [NewsletterAdminController::class, 'test'])->whereNumber('id')->middleware('throttle:10,1')->name('newsletter.campaign_tested');
    Route::post('campaigns/{id}/send', [NewsletterAdminController::class, 'send'])->whereNumber('id')->name('newsletter.campaign_started');
    Route::post('campaigns/{id}/pause', [NewsletterAdminController::class, 'pause'])->whereNumber('id')->name('newsletter.campaign_paused');
    Route::post('campaigns/{id}/continue', [NewsletterAdminController::class, 'continue'])->whereNumber('id')->middleware('throttle:10,1')->defaults('activity', false);
});
