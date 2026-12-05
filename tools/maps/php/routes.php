<?php

/*
 * Harita modülünün ucu: /api/v1/maps/config (herkese açık okuma; gerekçe tanımın `public`'inde). Modül kapalıyken 404.
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Maps\MapsController;

Route::get('maps/config', [MapsController::class, 'config'])->middleware('throttle:120,1');
