<?php

use App\Api\Http\EntryController;
use App\Api\Http\FileController;
use App\Api\Http\ModelController;
use App\Api\Http\PreviewController;
use App\Api\Http\UnknownAddressController;
use Illuminate\Support\Facades\Route;

// The content API, loaded by ApiServiceProvider. No session, cookies or CSRF.
// Each request says who it is with a key, or is nobody in particular. What a
// caller may do is decided by the services behind the controllers.

Route::prefix('api/v1')->name('api.v1.')->group(function () {
    Route::get('models', [ModelController::class, 'index'])->name('models.index');
    Route::get('models/{model}', [ModelController::class, 'show'])->name('models.show');

    Route::get('entries/{model}', [EntryController::class, 'index'])->name('entries.index');
    Route::post('entries/{model}', [EntryController::class, 'store'])->name('entries.store');
    Route::get('entries/{model}/{id}', [EntryController::class, 'show'])->name('entries.show');
    Route::patch('entries/{model}/{id}', [EntryController::class, 'update'])->name('entries.update');
    Route::delete('entries/{model}/{id}', [EntryController::class, 'destroy'])->name('entries.destroy');
    Route::post('entries/{model}/{id}/trash', [EntryController::class, 'trash'])->name('entries.trash');
    Route::post('entries/{model}/{id}/restore', [EntryController::class, 'restore'])->name('entries.restore');

    Route::get('files', [FileController::class, 'index'])->name('files.index');
    Route::post('files', [FileController::class, 'store'])->name('files.store');
    Route::get('files/{id}', [FileController::class, 'show'])->name('files.show');
    Route::patch('files/{id}', [FileController::class, 'update'])->name('files.update');

    Route::post('preview', PreviewController::class)->name('preview');
});

// Asked last, for every other address and method under /api, after routes a
// module adds too.
Route::any('/api/{address?}', UnknownAddressController::class)->where('address', '.*')->fallback()->name('api.unknown');
