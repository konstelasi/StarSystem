<?php

use App\Access\Ability;
use App\Ai\Http\AiSettingsController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

// Loaded by AiServiceProvider.

Route::middleware(['auth', 'site.member', 'verified'])->group(function () {
    // Connecting a provider decides where the site's content is sent and
    // what is spent, so it asks for the password again.
    Route::middleware([RequirePassword::class, 'can:'.Ability::AI_MANAGE])
        ->prefix('admin/ai')
        ->name('admin.ai.')
        ->controller(AiSettingsController::class)
        ->group(function () {
            Route::get('/', 'show')->name('show');
            Route::put('/', 'update')->name('update');
            Route::delete('/', 'destroy')->name('destroy');
            Route::post('test', 'test')->middleware('throttle:10,1,ai-test')->name('test');
        });
});
