<?php

/*
 * Mağaza'nın uçları: /api/v1 altında; modül bu projede kapalıyken 404 (`module:commerce`).
 *
 * - Ziyaretçi `/shop/…`: sepet, ödeme adımı, müşterinin siparişi. Sepet anahtarı HttpOnly çerezde; fiyat, stok ve
 *   kupon her adımda sunucuda hesaplanır (gerekçeler tanımın `public`'inde).
 * - Panel `/admin/commerce/…`: siparişler ve kuponlar. Ürünler içerik türüdür (`/admin/content/products`).
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Commerce\CommerceModule;
use Kodmob\Commerce\Http\MyOrdersController;
use Kodmob\Commerce\Http\OrdersController;
use Kodmob\Commerce\Http\ShopController;

Route::prefix('shop')->group(function () {
    Route::get('cart', [ShopController::class, 'cart'])->middleware(['throttle:120,1', 'bounded']);
    Route::post('cart/items', [ShopController::class, 'add'])->middleware('throttle:60,1');
    $line = '[a-z]+:[0-9]+(:[0-9a-f]{12})?';
    Route::patch('cart/items/{line}', [ShopController::class, 'update'])->where('line', $line)->middleware('throttle:60,1');
    Route::delete('cart/items/{line}', [ShopController::class, 'remove'])->where('line', $line)->middleware('throttle:60,1');
    Route::post('cart/coupon', [ShopController::class, 'coupon'])->middleware('throttle:20,1');
    Route::post('checkout', [ShopController::class, 'checkout'])->middleware('throttle:10,1');
    Route::get('orders/{number}', [ShopController::class, 'order'])->where('number', '[A-Z0-9-]{3,30}')->middleware(['throttle:30,1', 'bounded']);
    Route::post('orders/{number}/pay', [ShopController::class, 'pay'])->where('number', '[A-Z0-9-]{3,30}')->middleware('throttle:10,1');
});

// App › Siparişlerim (Kodmob 6.0, K84): oturumu olan kişinin doğrulanmış e-postasıyla verilmiş siparişleri.
Route::middleware(['auth.jwt', 'two_factor', 'activity'])->get('shop/my-orders', [MyOrdersController::class, 'index'])->middleware(['throttle:60,1', 'cursor:20']);

// Kodmob 6.0 (K81–K83): sayfa app'te de açılır; yönetime giriş yetkisi aranmaz, her uç kendi yetkisini ister.
Route::middleware(['auth.jwt', 'two_factor', 'activity'])->prefix('admin/commerce')->group(function () {
    Route::get('orders', [OrdersController::class, 'index'])->middleware(['cap:'.CommerceModule::VIEW_ORDERS, 'paged']);
    Route::get('orders/{id}', [OrdersController::class, 'show'])->whereNumber('id')->middleware('cap:'.CommerceModule::VIEW_ORDERS);
    Route::post('orders/{id}/status', [OrdersController::class, 'status'])->whereNumber('id')->middleware('cap:'.CommerceModule::MANAGE_ORDERS)->name('commerce.order_status');
    Route::get('coupons', [OrdersController::class, 'coupons'])->middleware(['cap:'.CommerceModule::MANAGE_COUPONS, 'paged']);
    Route::post('coupons', [OrdersController::class, 'saveCoupon'])->middleware('cap:'.CommerceModule::MANAGE_COUPONS)->name('commerce.coupon_created');
    Route::put('coupons/{id}', [OrdersController::class, 'saveCoupon'])->whereNumber('id')->middleware('cap:'.CommerceModule::MANAGE_COUPONS)->name('commerce.coupon_saved');
    Route::delete('coupons/{id}', [OrdersController::class, 'deleteCoupon'])->whereNumber('id')->middleware('cap:'.CommerceModule::MANAGE_COUPONS)->name('commerce.coupon_deleted');
});
