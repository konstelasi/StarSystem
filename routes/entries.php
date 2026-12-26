<?php

use App\Access\Ability;
use App\Http\Controllers\Admin\EntryBulkController;
use App\Http\Controllers\Admin\EntryController;
use App\Http\Controllers\Admin\EntryPreviewController;
use App\Http\Controllers\Admin\EntryProposalController;
use App\Http\Controllers\Admin\EntryVersionController;
use App\Http\Middleware\RefuseDeletingModel;
use Illuminate\Support\Facades\Route;

// Each route asks about the model in its URL, so a role that holds an ability
// for this model only still gets through here and nowhere else.
$onModel = fn (string $ability) => 'can:'.$ability.',model';

Route::middleware(['auth', 'site.member', 'verified', RefuseDeletingModel::class])
    ->prefix('admin/models/{model}/entries')
    ->name('admin.models.entries.')
    ->group(function () use ($onModel) {
        Route::get('/', [EntryController::class, 'index'])->middleware($onModel(Ability::ENTRIES_VIEW))->name('index')->whereNumber('model');
        Route::get('create', [EntryController::class, 'create'])->middleware($onModel(Ability::ENTRIES_CREATE))->name('create')->whereNumber('model');
        Route::post('/', [EntryController::class, 'store'])->middleware($onModel(Ability::ENTRIES_CREATE))->name('store')->whereNumber('model');
        Route::get('trash', [EntryController::class, 'trash'])->middleware($onModel(Ability::ENTRIES_VIEW))->name('trash')->whereNumber('model');
        Route::get('lookup', [EntryController::class, 'lookup'])->middleware($onModel(Ability::ENTRIES_VIEW))->name('lookup')->whereNumber('model');
        Route::get('{entry}', [EntryController::class, 'edit'])->middleware($onModel(Ability::ENTRIES_VIEW))->name('edit')->whereNumber(['model', 'entry']);
        Route::put('{entry}', [EntryController::class, 'update'])->middleware($onModel(Ability::ENTRIES_UPDATE))->name('update')->whereNumber(['model', 'entry']);
        Route::delete('{entry}', [EntryController::class, 'destroy'])->middleware($onModel(Ability::ENTRIES_DELETE))->name('destroy')->whereNumber(['model', 'entry']);
        Route::post('{entry}/trash', [EntryController::class, 'moveToTrash'])->middleware($onModel(Ability::ENTRIES_TRASH))->name('trash.store')->whereNumber(['model', 'entry']);
        Route::post('{entry}/restore', [EntryController::class, 'restore'])->middleware($onModel(Ability::ENTRIES_RESTORE))->name('restore')->whereNumber(['model', 'entry']);

        // Sends the browser to the site's outside website with a preview code.
        Route::get('{entry}/preview', EntryPreviewController::class)->middleware([$onModel(Ability::ENTRIES_VIEW), 'throttle:30,1,entry-preview'])->name('preview')->whereNumber(['model', 'entry']);

        // Deciding on a suggested change.
        Route::post('{entry}/proposals/{proposal}/accept', [EntryProposalController::class, 'accept'])->middleware($onModel(Ability::ENTRIES_UPDATE))->name('proposals.accept')->whereNumber(['model', 'entry', 'proposal']);
        Route::delete('{entry}/proposals/{proposal}', [EntryProposalController::class, 'destroy'])->middleware($onModel(Ability::ENTRIES_UPDATE))->name('proposals.destroy')->whereNumber(['model', 'entry', 'proposal']);

        // One action on the entries ticked in the list or in the trash.
        Route::post('bulk/trash', [EntryBulkController::class, 'trash'])->middleware($onModel(Ability::ENTRIES_TRASH))->name('bulk.trash')->whereNumber('model');
        Route::post('bulk/restore', [EntryBulkController::class, 'restore'])->middleware($onModel(Ability::ENTRIES_RESTORE))->name('bulk.restore')->whereNumber('model');
        Route::post('bulk/delete', [EntryBulkController::class, 'destroy'])->middleware($onModel(Ability::ENTRIES_DELETE))->name('bulk.destroy')->whereNumber('model');
        Route::post('bulk/publish', [EntryBulkController::class, 'publish'])->middleware([$onModel(Ability::ENTRIES_UPDATE), $onModel(Ability::ENTRIES_PUBLISH)])->name('bulk.publish')->whereNumber('model');
        Route::post('bulk/unpublish', [EntryBulkController::class, 'unpublish'])->middleware([$onModel(Ability::ENTRIES_UPDATE), $onModel(Ability::ENTRIES_PUBLISH)])->name('bulk.unpublish')->whereNumber('model');

        Route::get('{entry}/versions', [EntryVersionController::class, 'index'])->middleware($onModel(Ability::ENTRIES_VIEW))->name('versions.index')->whereNumber(['model', 'entry']);
        Route::delete('{entry}/versions', [EntryVersionController::class, 'destroy'])->middleware($onModel(Ability::ENTRIES_DELETE))->name('versions.destroy')->whereNumber(['model', 'entry']);
        Route::get('{entry}/versions/{version}', [EntryVersionController::class, 'show'])->middleware($onModel(Ability::ENTRIES_VIEW))->name('versions.show')->whereNumber(['model', 'entry', 'version']);
        Route::post('{entry}/versions/{version}/restore', [EntryVersionController::class, 'restore'])->middleware($onModel(Ability::ENTRIES_UPDATE))->name('versions.restore')->whereNumber(['model', 'entry', 'version']);
    });

Route::put('admin/entry-history', [EntryVersionController::class, 'limits'])
    ->middleware(['auth', 'site.member', 'verified', 'can:'.Ability::HISTORY_UPDATE])
    ->name('admin.entry-history.update');
