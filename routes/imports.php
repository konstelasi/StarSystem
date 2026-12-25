<?php

use App\Access\Ability;
use App\Http\Controllers\Admin\ImportController;
use Illuminate\Support\Facades\Route;

// Loaded by ImportServiceProvider.

Route::middleware(['auth', 'site.member', 'verified', 'can:'.Ability::IMPORT_RUN])
    ->prefix('admin/import')
    ->name('admin.import.')
    ->controller(ImportController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('pick', 'pick')->name('pick');
        Route::get('{import}', 'show')->name('show')->whereNumber('import');
        Route::post('{import}/start', 'start')->name('start')->whereNumber('import');
        Route::post('{import}/step', 'step')->name('step')->whereNumber('import');
        Route::post('{import}/undo', 'undo')->name('undo')->whereNumber('import');
        Route::delete('{import}', 'destroy')->name('destroy')->whereNumber('import');
    });
