<?php

/*
 * Sosyal'in uçları (Site üyeliği'ne takılı): Akış okumak herkese açık, yazmak üyeye (sınırlar serviste de; gerekçeler
 * tanımın `public`'inde). Panel: İçerik › Gönderiler (`km_moderate_social`).
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Social\AdminSocialController;
use Kodmob\Social\SocialController;

Route::prefix('members/social')->group(function () {
    Route::get('posts', [SocialController::class, 'index'])->middleware('throttle:120,1');
    Route::post('posts', [SocialController::class, 'store'])->middleware('throttle:20,1');
    Route::delete('posts/{id}', [SocialController::class, 'destroy'])->whereNumber('id')->middleware('throttle:30,1');
    Route::post('posts/{id}/like', [SocialController::class, 'like'])->whereNumber('id')->middleware('throttle:60,1');
    Route::get('posts/{id}/comments', [SocialController::class, 'comments'])->whereNumber('id')->middleware('throttle:120,1');
    Route::post('posts/{id}/comments', [SocialController::class, 'comment'])->whereNumber('id')->middleware('throttle:30,1');
    Route::delete('comments/{id}', [SocialController::class, 'deleteComment'])->whereNumber('id')->middleware('throttle:30,1');
});

Route::middleware(['auth.jwt', 'two_factor', 'activity', 'cap:km_access_panel', 'cap:km_moderate_social'])->prefix('admin/social')->group(function () {
    Route::get('posts', [AdminSocialController::class, 'index']);
    Route::post('posts/{id}', [AdminSocialController::class, 'update'])->whereNumber('id')->name('social.post_updated');
});
