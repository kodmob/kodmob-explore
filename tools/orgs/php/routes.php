<?php

/*
 * Kurumlar (/api/v1/orgs, /api/v1/admin/orgs). Kişinin uçları oturumu olan herkese (Üye de; gerekçeler tanımın
 * `public`'inde), kurumdaki rol uçta denetlenir; kişinin işlemleri İşlem Geçmişi'ne yazılmaz (Hesabım gibi). Yönetimin
 * uçları Kullanıcılar'ın yetkileriyle.
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Orgs\AdminOrgsController;
use Kodmob\Orgs\OrgsController;

Route::middleware(['auth.jwt', 'two_factor', 'activity'])->prefix('orgs')->group(function () {
    Route::get('/', [OrgsController::class, 'index'])->middleware('throttle:60,1');
    Route::post('/', [OrgsController::class, 'create'])->middleware('throttle:5,1')->defaults('activity', false);
    Route::post('accept', [OrgsController::class, 'accept'])->middleware('throttle:10,1')->defaults('activity', false);
    Route::post('decline', [OrgsController::class, 'decline'])->middleware('throttle:10,1')->defaults('activity', false);
    Route::put('{id}', [OrgsController::class, 'update'])->whereNumber('id')->middleware('throttle:20,1')->defaults('activity', false);
    Route::delete('{id}', [OrgsController::class, 'destroy'])->whereNumber('id')->middleware('throttle:5,1')->defaults('activity', false);
    Route::post('{id}/leave', [OrgsController::class, 'leave'])->whereNumber('id')->middleware('throttle:10,1')->defaults('activity', false);
    Route::get('{id}/members', [OrgsController::class, 'members'])->whereNumber('id')->middleware('throttle:60,1');
    Route::post('{id}/invites', [OrgsController::class, 'invite'])->whereNumber('id')->middleware('throttle:20,1')->defaults('activity', false);
    Route::delete('{id}/invites/{invite}', [OrgsController::class, 'cancelInvite'])->whereNumber('id')->whereNumber('invite')->middleware('throttle:30,1')->defaults('activity', false);
    Route::put('{id}/members/{user}', [OrgsController::class, 'updateMember'])->whereNumber('id')->whereNumber('user')->middleware('throttle:30,1')->defaults('activity', false);
    Route::delete('{id}/members/{user}', [OrgsController::class, 'removeMember'])->whereNumber('id')->whereNumber('user')->middleware('throttle:30,1')->defaults('activity', false);
});

Route::middleware(['auth.jwt', 'two_factor', 'activity', 'cap:km_access_panel'])->prefix('admin/orgs')->group(function () {
    Route::get('/', [AdminOrgsController::class, 'index'])->middleware('cap:km_view_users');
    Route::get('{id}', [AdminOrgsController::class, 'show'])->whereNumber('id')->middleware('cap:km_view_users');
    Route::post('/', [AdminOrgsController::class, 'store'])->middleware('cap:km_manage_users')->name('member_orgs.created');
    Route::put('{id}', [AdminOrgsController::class, 'update'])->whereNumber('id')->middleware('cap:km_manage_users')->name('member_orgs.updated');
    Route::delete('{id}', [AdminOrgsController::class, 'destroy'])->whereNumber('id')->middleware('cap:km_manage_users')->name('member_orgs.deleted');
    Route::post('{id}/invites', [AdminOrgsController::class, 'invite'])->whereNumber('id')->middleware('cap:km_manage_users')->name('member_orgs.invited');
    Route::put('{id}/members/{user}', [AdminOrgsController::class, 'updateMember'])->whereNumber('id')->whereNumber('user')->middleware('cap:km_manage_users')->name('member_orgs.member_updated');
    Route::delete('{id}/members/{user}', [AdminOrgsController::class, 'removeMember'])->whereNumber('id')->whereNumber('user')->middleware('cap:km_manage_users')->name('member_orgs.member_removed');
});
