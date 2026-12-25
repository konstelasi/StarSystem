<?php

use App\Access\Ability;
use App\Http\Middleware\RedirectToMainDomain;
use App\Http\Middleware\ResolveSite;
use Illuminate\Support\Facades\Route;
use Modules\Frontend\Http\FrontendController;
use Modules\Frontend\Http\SiteController;
use Modules\Frontend\Http\ThemeAssetController;

// Loaded by FrontendServiceProvider, so none of these exists while the module is
// off.

// A theme's prebuilt files. No session, cookies or site: the same files
// serve every site, and the response stays cacheable.
Route::get('/_themes/{name}/{path}', ThemeAssetController::class)
    ->where('name', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->where('path', '.*')
    ->name('themes.asset');

// The public pages. Only the site is resolved: no session, cookies or CSRF,
// so each page is the same for every visitor and can be kept for the next.
// The fallback answers any other GET address, after every other route had
// its chance, and shows a published entry or the theme's 404 page.
Route::middleware([ResolveSite::class, RedirectToMainDomain::class])->group(function () {
    Route::get('/', [FrontendController::class, 'home'])->name('home');
    Route::fallback([FrontendController::class, 'show']);
});

// The theme the site shows and which models it publishes, and where.
Route::middleware('module-admin')->prefix('admin/site')->name('admin.site.')->controller(SiteController::class)->group(function () {
    Route::get('/', 'index')->middleware('can:'.Ability::SITE_VIEW)->name('index');
    Route::put('/', 'update')->middleware('can:'.Ability::SITE_UPDATE)->name('update');
});
