<?php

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
