<?php

/*
 * Görevlerin uçları: /api/v1/admin/tasks; modül bu projede kapalıyken 404 (`module:tasks`). Görünürlük ve düzenleme
 * hakkı Kodmob\Tasks\Tasks'ta (kendi görevleri / bütün görevler / onay).
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Tasks\TasksController;
use Kodmob\Tasks\TasksModule;

// Kodmob 6.0 (K81–K83): sayfa app'te de açılır; yönetime giriş yetkisi aranmaz, her uç kendi yetkisini ister.
Route::middleware(['auth.jwt', 'two_factor', 'activity', 'cap:'.TasksModule::USE])->prefix('admin/tasks')->group(function () {
    Route::get('/', [TasksController::class, 'index'])->middleware('paged:25');
    Route::get('calendar', [TasksController::class, 'calendar'])->middleware('bounded');
    Route::get('options', [TasksController::class, 'options']);
    Route::get('map', [TasksController::class, 'map'])->middleware('bounded');
    Route::get('summary', [TasksController::class, 'summary']);
    Route::get('approvals', [TasksController::class, 'approvals'])->middleware('bounded');
    Route::get('{id}', [TasksController::class, 'show'])->whereNumber('id');
    Route::post('/', [TasksController::class, 'store'])->middleware('throttle:60,1')->name('tasks.created');
    Route::put('{id}', [TasksController::class, 'update'])->whereNumber('id')->name('tasks.updated');
    Route::post('{id}/status', [TasksController::class, 'status'])->whereNumber('id')->name('tasks.status_changed');
    Route::post('{id}/approve', [TasksController::class, 'approve'])->whereNumber('id')->name('tasks.approved');
    Route::post('{id}/reject', [TasksController::class, 'reject'])->whereNumber('id')->name('tasks.rejected');
    Route::post('{id}/comments', [TasksController::class, 'comment'])->whereNumber('id')->middleware('throttle:60,1')->name('tasks.commented');
    Route::delete('{id}', [TasksController::class, 'destroy'])->whereNumber('id')->name('tasks.deleted');
});
