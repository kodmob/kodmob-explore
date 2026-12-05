<?php

/*
 * Birlikte çalışma: /api/v1/presence; modül bu projede kapalıyken 404 (`module:collab`). Sinyal ve ayrılma işlem
 * geçmişine yazılmaz (hareket kaydı tutulmaz).
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Collab\PresenceController;

Route::middleware(['auth.jwt', 'two_factor', 'cap:km_access_panel', 'throttle:240,1'])->prefix('presence')->group(function () {
    Route::post('/', [PresenceController::class, 'beat'])->defaults('activity', false);
    Route::post('leave', [PresenceController::class, 'leave'])->defaults('activity', false);
});
