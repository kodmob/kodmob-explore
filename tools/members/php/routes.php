<?php

/*
 * Site üyeliğinin uçları: /api/v1 altında; modül bu projede kapalıyken 404 (`module:members`).
 *
 * - Üye: oturum HttpOnly çerezde (km_member), panelden ayrı; herkese açık uçların gerekçesi tanımın `public`'inde.
 * - Panel: üyeler (kişisel veri) ve şikâyetler (Gelenler › Şikâyetler; MemberReports).
 */

use Illuminate\Support\Facades\Route;
use Kodmob\Members\AccountController;
use Kodmob\Members\AdminMembersController;
use Kodmob\Members\AdminOrgsController;
use Kodmob\Members\AdminReportsController;
use Kodmob\Members\MemberContentController;
use Kodmob\Members\MemberSafetyController;
use Kodmob\Members\MembersController;
use Kodmob\Members\OrgsController;

Route::prefix('members')->group(function () {
    Route::get('me', [MembersController::class, 'me'])->middleware('throttle:120,1');
    Route::post('register', [MembersController::class, 'register'])->middleware('throttle:10,1');
    Route::post('login', [MembersController::class, 'login'])->middleware('throttle:10,1');
    Route::post('logout', [MembersController::class, 'logout']);
    Route::post('verify', [MembersController::class, 'verify'])->middleware('throttle:20,1');
    Route::post('verify/resend', [MembersController::class, 'resend'])->middleware('throttle:3,1');
    Route::post('forgot', [MembersController::class, 'forgot'])->middleware('throttle:5,1');
    Route::post('reset', [MembersController::class, 'reset'])->middleware('throttle:10,1');
    Route::put('me', [MembersController::class, 'update'])->middleware('throttle:30,1');
    Route::post('password', [MembersController::class, 'password'])->middleware('throttle:10,1');
    Route::get('notifications', [MembersController::class, 'notifications'])->middleware('throttle:60,1');
    Route::post('notifications/read', [MembersController::class, 'notificationsRead'])->middleware('throttle:60,1');
    Route::post('phone/code', [MembersController::class, 'phoneCode'])->middleware('throttle:6,1');
    Route::post('phone/verify', [MembersController::class, 'phoneVerify'])->middleware('throttle:10,1');
    Route::post('phone/start', [MembersController::class, 'phoneStart'])->middleware('throttle:6,1');
    Route::post('phone/enter', [MembersController::class, 'phoneEnter'])->middleware('throttle:10,1');
    Route::post('forgot/sms', [MembersController::class, 'forgotSms'])->middleware('throttle:6,1');
    Route::post('reset/sms', [MembersController::class, 'resetSms'])->middleware('throttle:10,1');
    Route::post('delete', [MembersController::class, 'delete'])->middleware('throttle:5,1');
    Route::get('orders', [MembersController::class, 'orders'])->middleware('throttle:60,1');
    Route::get('google', [MembersController::class, 'google'])->middleware('throttle:20,1');
    Route::get('google/callback', [MembersController::class, 'googleCallback'])->middleware('throttle:20,1');
    Route::get('apple', [MembersController::class, 'apple'])->middleware('throttle:20,1');
    Route::post('apple/callback', [MembersController::class, 'appleCallback'])->middleware('throttle:20,1');
    Route::post('unlink', [MembersController::class, 'unlink'])->middleware('throttle:10,1');
    Route::post('push/subscribe', [MembersController::class, 'pushSubscribe'])->middleware('throttle:20,1');
    Route::post('push/unsubscribe', [MembersController::class, 'pushUnsubscribe'])->middleware('throttle:20,1');
    // Üyenin kayıtları (içerik türü memberEntry; MemberContent): yalnızca kendi kaydı, üye başına saatlik sınır da.
    Route::get('content', [MemberContentController::class, 'types'])->middleware('throttle:120,1');
    Route::get('content/{type}', [MemberContentController::class, 'index'])->where('type', '[a-z0-9_-]+')->middleware('throttle:120,1');
    Route::get('content/{type}/{id}', [MemberContentController::class, 'show'])->where('type', '[a-z0-9_-]+')->whereNumber('id')->middleware('throttle:120,1');
    Route::post('content/{type}', [MemberContentController::class, 'create'])->where('type', '[a-z0-9_-]+')->middleware('throttle:20,1');
    Route::put('content/{type}/{id}', [MemberContentController::class, 'update'])->where('type', '[a-z0-9_-]+')->whereNumber('id')->middleware('throttle:20,1');
    Route::delete('content/{type}/{id}', [MemberContentController::class, 'delete'])->where('type', '[a-z0-9_-]+')->whereNumber('id')->middleware('throttle:20,1');
    Route::post('media', [MemberContentController::class, 'upload'])->middleware('throttle:20,1');
    // Engelleme ve şikâyet (mesajlar ve sosyal ortak; MemberBlocks, MemberReports).
    Route::get('blocks', [MemberSafetyController::class, 'blocks'])->middleware('throttle:60,1');
    Route::post('blocks', [MemberSafetyController::class, 'block'])->middleware('throttle:20,1');
    Route::delete('blocks/{username}', [MemberSafetyController::class, 'unblock'])->where('username', '[a-z0-9._-]{1,40}')->middleware('throttle:20,1');
    Route::post('reports', [MemberSafetyController::class, 'report'])->middleware('throttle:10,1');
    // Üye paneli (Hesabım) ve 3. Arayüz Portalı (AccountPages + PortalRegistry): menü, gruplar, parçalar ve public hidrasyon.
    Route::get('account', [AccountController::class, 'index'])->middleware('throttle:120,1');
    Route::get('account/pages/{key}', [AccountController::class, 'page'])->where('key', '[a-z][a-z0-9-]{1,40}')->middleware('throttle:120,1');
    Route::get('portal', [AccountController::class, 'portal'])->middleware('throttle:120,1');
    Route::get('portal/pages/{key}', [AccountController::class, 'portalPage'])->where('key', '[a-z][a-z0-9-]{1,40}')->middleware('throttle:120,1');
    Route::get('context', [AccountController::class, 'context'])->middleware('throttle:120,1');
    // Kurumlar (Organizations): rol her uçta sunucuda; kurumlar kapalıysa 404.
    Route::get('orgs', [OrgsController::class, 'index'])->middleware('throttle:60,1');
    Route::post('orgs', [OrgsController::class, 'create'])->middleware('throttle:5,1');
    Route::post('orgs/accept', [OrgsController::class, 'accept'])->middleware('throttle:10,1');
    Route::post('orgs/decline', [OrgsController::class, 'decline'])->middleware('throttle:10,1');
    Route::put('orgs/{id}', [OrgsController::class, 'update'])->whereNumber('id')->middleware('throttle:20,1');
    Route::delete('orgs/{id}', [OrgsController::class, 'destroy'])->whereNumber('id')->middleware('throttle:5,1');
    Route::post('orgs/{id}/leave', [OrgsController::class, 'leave'])->whereNumber('id')->middleware('throttle:10,1');
    Route::get('orgs/{id}/members', [OrgsController::class, 'members'])->whereNumber('id')->middleware('throttle:60,1');
    Route::post('orgs/{id}/invites', [OrgsController::class, 'invite'])->whereNumber('id')->middleware('throttle:20,1');
    Route::delete('orgs/{id}/invites/{invite}', [OrgsController::class, 'cancelInvite'])->whereNumber('id')->whereNumber('invite')->middleware('throttle:30,1');
    Route::put('orgs/{id}/members/{member}', [OrgsController::class, 'updateMember'])->whereNumber('id')->whereNumber('member')->middleware('throttle:30,1');
    Route::delete('orgs/{id}/members/{member}', [OrgsController::class, 'removeMember'])->whereNumber('id')->whereNumber('member')->middleware('throttle:30,1');
});

Route::middleware(['auth.jwt', 'two_factor', 'activity', 'cap:km_access_panel'])->prefix('admin')->group(function () {
    Route::get('members', [AdminMembersController::class, 'index'])->middleware('cap:km_view_members');
    Route::put('members/{id}', [AdminMembersController::class, 'update'])->whereNumber('id')->middleware('cap:km_manage_members')->name('members.updated');
    Route::delete('members/{id}', [AdminMembersController::class, 'destroy'])->whereNumber('id')->middleware('cap:km_manage_members')->name('members.deleted');
    Route::get('member-reports', [AdminReportsController::class, 'index'])->middleware('cap:km_moderate_members');
    Route::post('member-reports/{id}', [AdminReportsController::class, 'resolve'])->whereNumber('id')->middleware('cap:km_moderate_members')->name('member_reports.resolved');
    // Kurumlar (kuş bakışı; Organizations): görme km_view_members, yazma km_manage_members.
    Route::get('member-orgs', [AdminOrgsController::class, 'index'])->middleware('cap:km_view_members');
    Route::get('member-orgs/{id}', [AdminOrgsController::class, 'show'])->whereNumber('id')->middleware('cap:km_view_members');
    Route::post('member-orgs', [AdminOrgsController::class, 'store'])->middleware('cap:km_manage_members')->name('member_orgs.created');
    Route::put('member-orgs/{id}', [AdminOrgsController::class, 'update'])->whereNumber('id')->middleware('cap:km_manage_members')->name('member_orgs.updated');
    Route::delete('member-orgs/{id}', [AdminOrgsController::class, 'destroy'])->whereNumber('id')->middleware('cap:km_manage_members')->name('member_orgs.deleted');
    Route::post('member-orgs/{id}/invites', [AdminOrgsController::class, 'invite'])->whereNumber('id')->middleware('cap:km_manage_members')->name('member_orgs.invited');
    Route::put('member-orgs/{id}/members/{member}', [AdminOrgsController::class, 'updateMember'])->whereNumber('id')->whereNumber('member')->middleware('cap:km_manage_members')->name('member_orgs.member_updated');
    Route::delete('member-orgs/{id}/members/{member}', [AdminOrgsController::class, 'removeMember'])->whereNumber('id')->whereNumber('member')->middleware('cap:km_manage_members')->name('member_orgs.member_removed');
});
