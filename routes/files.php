<?php

use App\Access\Ability;
use App\Files\Http\FileApiController;
use App\Files\Http\MediaLibraryController;
use App\Files\Http\ServeFileController;
use App\Http\Middleware\ResolveSite;
use Illuminate\Support\Facades\Route;

// Loaded by FilesServiceProvider.

// Public uploads. Only the site is resolved: no session, cookies or CSRF,
// so each request stays cheap and the response stays cacheable.
Route::get('/files/{uuid}/{name?}', ServeFileController::class)
    ->middleware(ResolveSite::class)
    ->where('uuid', '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}')
    ->name('files.show');

Route::middleware(['web', 'auth', 'site.member', 'verified', 'can:'.Ability::MEDIA_VIEW])
    ->get('admin/files', MediaLibraryController::class)
    ->name('admin.files');

// The media library's JSON API, also used by <FilePicker>.
Route::middleware(['web', 'auth', 'site.member', 'verified'])
    ->prefix('admin/api/files')
    ->name('admin.api.files.')
    ->controller(FileApiController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware('can:'.Ability::MEDIA_VIEW)->name('index');
        Route::get('{uuid}/uses', 'uses')->middleware('can:'.Ability::MEDIA_VIEW)->name('uses');
        Route::post('/', 'store')->middleware('can:'.Ability::MEDIA_UPLOAD)->name('store');
        Route::patch('{uuid}', 'update')->middleware('can:'.Ability::MEDIA_UPDATE)->name('update');
        Route::delete('{uuid}', 'destroy')->middleware('can:'.Ability::MEDIA_DELETE)->name('destroy');
        Route::post('{uuid}/restore', 'restore')->middleware('can:'.Ability::MEDIA_DELETE)->name('restore');
        Route::delete('{uuid}/trash', 'purge')->middleware('can:'.Ability::MEDIA_DELETE)->name('purge');
    });
