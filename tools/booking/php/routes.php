<?php

/*
 * Rezervasyon'un uçları: /api/v1 altında; modül (ya da takıldığı Mağaza) bu projede kapalıyken 404 (`module:booking`).
 *
 * - Ziyaretçi: tarih seçici (`/shop/bookings/{kayıt}/availability`) ve fiyat dökümü (`/shop/bookings/quote`); sepete
 *   ekleme Mağaza'nın ucuyla (`POST /shop/cart/items`, `type: booking`).
 * - Panel: `/admin/commerce/bookings` rezervasyonlar (`km_view_bookings`).
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Booking\BookingModule;
use Kodmob\Booking\BookingsController;

Route::get('shop/bookings/{tour}/availability', [BookingsController::class, 'availability'])->whereNumber('tour')->middleware('throttle:60,1');
Route::post('shop/bookings/quote', [BookingsController::class, 'quote'])->middleware('throttle:60,1');

// Kodmob 6.0 (K81–K83): sayfa app'te de açılır; yönetime giriş yetkisi aranmaz, her uç kendi yetkisini ister.
Route::middleware(['auth.jwt', 'two_factor', 'activity', 'cap:'.BookingModule::VIEW_BOOKINGS])->group(function () {
    Route::get('admin/commerce/bookings', [BookingsController::class, 'index'])->middleware('paged:50');
});
