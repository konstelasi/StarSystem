<?php

use App\Access\Ability;
use App\Ai\Http\AiSettingsController;
use App\Ai\Http\DescribePictureController;
use App\Ai\Http\SuggestBlocksController;
use App\Ai\Http\SuggestFieldsController;
use App\Ai\Http\WritingHelpController;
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

    // Each kind of help also asks for the ability to make that change by
    // hand. The limit is per person, on top of the site's monthly one.
    Route::middleware(['can:'.Ability::AI_USE, 'throttle:20,1,ai-help'])
        ->prefix('admin/ai/help')
        ->name('admin.ai.help.')
        ->group(function () {
            Route::post('fields/{model}', SuggestFieldsController::class)->middleware('can:'.Ability::MODELS_UPDATE.',model')->name('fields')->whereNumber('model');
            Route::post('text/{model}', WritingHelpController::class)->name('text')->whereNumber('model');
            Route::post('blocks/{model}', SuggestBlocksController::class)->name('blocks')->whereNumber('model');
            Route::post('picture/{uuid}', DescribePictureController::class)->middleware('can:'.Ability::MEDIA_UPDATE)->name('picture')->whereUuid('uuid');
        });
});
