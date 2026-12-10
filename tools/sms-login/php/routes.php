<?php

/*
 * Telefonla giriş (/api/v1/auth/sms): kod ve giriş. Sınırlar serviste de (SmsLogin). Gerekçeler tanımın `public`'inde.
 */

use Illuminate\Support\Facades\Route;
use Kodmob\SmsLogin\SmsLoginController;

Route::post('auth/sms/start', [SmsLoginController::class, 'start'])->middleware('throttle:10,1');
Route::post('auth/sms/enter', [SmsLoginController::class, 'enter'])->middleware('throttle:20,1');
