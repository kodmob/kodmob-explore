<?php

/*
 * Google ile giriş (/api/v1/auth/google): başlangıç ve dönüş. Gerekçeler tanımın `public`'inde.
 */

use Illuminate\Support\Facades\Route;
use Kodmob\GoogleLogin\GoogleController;

Route::get('auth/google', [GoogleController::class, 'start'])->middleware('throttle:20,1');
Route::get('auth/google/callback', [GoogleController::class, 'callback'])->middleware('throttle:20,1');
