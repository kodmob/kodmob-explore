<?php

/*
 * Mesajların uçları (/api/v1/messages): oturumu olan herkese (Üye de); sınırlar serviste de (saatte 30 mesaj, günde 10
 * yeni konuşma). Özel yazışma İşlem Geçmişi'ne yazılmaz. Gerekçeler tanımın `public`'inde.
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Messages\MessagesController;

Route::middleware(['auth.jwt', 'two_factor', 'activity'])->prefix('messages')->group(function () {
    Route::get('/', [MessagesController::class, 'index'])->middleware('throttle:60,1');
    Route::get('unread', [MessagesController::class, 'unread'])->middleware('throttle:120,1');
    Route::post('/', [MessagesController::class, 'start'])->middleware('throttle:20,1')->defaults('activity', false);
    Route::get('{id}', [MessagesController::class, 'show'])->whereNumber('id')->middleware('throttle:120,1');
    Route::post('{id}', [MessagesController::class, 'send'])->whereNumber('id')->middleware('throttle:30,1')->defaults('activity', false);
    Route::delete('{id}', [MessagesController::class, 'clear'])->whereNumber('id')->middleware('throttle:20,1')->defaults('activity', false);
});
