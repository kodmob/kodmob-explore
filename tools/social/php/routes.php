<?php

/*
 * Sosyal'in uçları (/api/v1/social): Akış okumak herkese açık (oturum jetonu varsa "beğendim" işareti), yazmak oturumu
 * olan herkese (Üye de; sınırlar serviste de; gerekçeler tanımın `public`'inde). Kişinin paylaşımı İşlem Geçmişi'ne
 * yazılmaz. Yönetim: İçerik › Gönderiler (`km_moderate_social`).
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Social\AdminSocialController;
use Kodmob\Social\SocialController;

Route::prefix('social')->group(function () {
    Route::get('posts', [SocialController::class, 'index'])->middleware(['throttle:120,1', 'cursor:20']);
    Route::get('posts/{id}/comments', [SocialController::class, 'comments'])->whereNumber('id')->middleware(['throttle:120,1', 'cursor:50']);
    Route::middleware(['auth.jwt', 'two_factor', 'activity'])->group(function () {
        Route::post('posts', [SocialController::class, 'store'])->middleware('throttle:20,1')->defaults('activity', false);
        Route::post('images', [SocialController::class, 'upload'])->middleware('throttle:20,1')->defaults('activity', false);
        Route::delete('posts/{id}', [SocialController::class, 'destroy'])->whereNumber('id')->middleware('throttle:30,1')->defaults('activity', false);
        Route::post('posts/{id}/like', [SocialController::class, 'like'])->whereNumber('id')->middleware('throttle:60,1')->defaults('activity', false);
        Route::post('posts/{id}/comments', [SocialController::class, 'comment'])->whereNumber('id')->middleware('throttle:30,1')->defaults('activity', false);
        Route::delete('comments/{id}', [SocialController::class, 'deleteComment'])->whereNumber('id')->middleware('throttle:30,1')->defaults('activity', false);
    });
});

Route::middleware(['auth.jwt', 'two_factor', 'activity', 'cap:km_access_panel', 'cap:km_moderate_social'])->prefix('admin/social')->group(function () {
    Route::get('posts', [AdminSocialController::class, 'index'])->middleware('paged');
    Route::post('posts/{id}', [AdminSocialController::class, 'update'])->whereNumber('id')->name('social.post_updated');
});
