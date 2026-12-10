<?php

/*
 * Apple ile giriş (/api/v1/auth/apple): başlangıç ve dönüş (Apple form_post ile döner). Gerekçeler tanımın `public`'inde.
 */

use Illuminate\Support\Facades\Route;
use Kodmob\AppleLogin\AppleController;

Route::get('auth/apple', [AppleController::class, 'start'])->middleware('throttle:20,1');
Route::post('auth/apple/callback', [AppleController::class, 'callback'])->middleware('throttle:20,1');
