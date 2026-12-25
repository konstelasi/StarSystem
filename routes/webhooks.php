<?php

use App\Access\Ability;
use App\Http\Controllers\Admin\WebhookController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

// The addresses of services that are called. Letting a service in is one
// decision whichever way the calls go, so the abilities of API keys cover it,
// and a new address is worth a password like a new key.
Route::middleware(['auth', 'site.member', 'verified', RequirePassword::class])
    ->prefix('admin/webhooks')
    ->name('admin.webhooks.')
    ->controller(WebhookController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware('can:'.Ability::KEYS_VIEW)->name('index');
        Route::post('/', 'store')->middleware(['can:'.Ability::KEYS_CREATE, 'throttle:10,1,webhook-add'])->name('store');
        // Throttled, since each press makes the server call another one.
        Route::post('{webhook}/test', 'test')->middleware(['can:'.Ability::KEYS_CREATE, 'throttle:6,1,webhook-test'])->name('test')->whereNumber('webhook');
        Route::put('{webhook}', 'update')->middleware('can:'.Ability::KEYS_CREATE)->name('update')->whereNumber('webhook');
        Route::delete('{webhook}', 'destroy')->middleware('can:'.Ability::KEYS_REVOKE)->name('destroy')->whereNumber('webhook');
    });
