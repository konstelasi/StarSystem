<?php

use App\Access\Ability;
use App\AiApps\Http\AiAppsController;
use App\AiApps\Http\ConnectController;
use App\AiApps\Http\McpController;
use App\AiApps\Http\OnlyWhenOn;
use App\AiApps\Http\PublicDocumentsController;
use App\AiApps\Http\TokenController;
use App\Http\Middleware\ResolveSite;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

// Loaded by AiAppsServiceProvider.

// What an AI app calls by itself. No session, cookies or CSRF, since it
// proves who it is with a key.
Route::middleware([ResolveSite::class, OnlyWhenOn::class])->group(function () {
    Route::controller(PublicDocumentsController::class)->group(function () {
        Route::get('/.well-known/oauth-protected-resource', 'resource')->name('ai-apps.resource');
        Route::get('/.well-known/oauth-protected-resource/api/mcp', 'resource');
        Route::get('/.well-known/oauth-authorization-server', 'server')->name('ai-apps.server');
    });

    // Any method, so that the controller can refuse the others in the way an
    // app understands.
    Route::any('/api/mcp', McpController::class)->name('ai-apps.endpoint');
    Route::post('/api/mcp/token', TokenController::class)->name('ai-apps.token');
});

// Where an app sends the person's browser. Who may connect an app is asked
// in the controller, which tells the others whom to ask.
Route::middleware(['web', OnlyWhenOn::class, 'auth', 'site.member', 'verified'])->controller(ConnectController::class)->group(function () {
    Route::get('/admin/connect', 'show')->name('admin.connect');
    Route::post('/admin/connect', 'store')->name('admin.connect.store');
});

Route::middleware(['web', 'auth', 'site.member', 'verified', RequirePassword::class])
    ->prefix('admin/ai-apps')
    ->name('admin.ai-apps.')
    ->controller(AiAppsController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware('can:'.Ability::KEYS_VIEW)->name('index');
        // Which ability the switch needs depends on which way it goes.
        Route::put('/', 'update')->middleware('can:'.Ability::KEYS_VIEW)->name('update');
        Route::delete('{key}', 'destroy')->middleware('can:'.Ability::KEYS_REVOKE)->name('destroy')->whereNumber('key');
    });
