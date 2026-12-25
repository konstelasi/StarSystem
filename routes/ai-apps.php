<?php

use App\AiApps\Http\ConnectController;
use App\AiApps\Http\OnlyWhenOn;
use App\AiApps\Http\PublicDocumentsController;
use App\AiApps\Http\TokenController;
use App\Http\Middleware\ResolveSite;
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

    Route::post('/api/mcp/token', TokenController::class)->name('ai-apps.token');
});

// Where an app sends the person's browser. Who may connect an app is asked
// in the controller, which tells the others whom to ask.
Route::middleware(['web', OnlyWhenOn::class, 'auth', 'site.member', 'verified'])->controller(ConnectController::class)->group(function () {
    Route::get('/admin/connect', 'show')->name('admin.connect');
    Route::post('/admin/connect', 'store')->name('admin.connect.store');
});
