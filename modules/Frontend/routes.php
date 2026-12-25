<?php

use App\Access\Ability;
use App\Http\Middleware\RedirectToMainDomain;
use App\Http\Middleware\RefuseDeletingModel;
use App\Http\Middleware\ResolveSite;
use Illuminate\Support\Facades\Route;
use Modules\Frontend\Http\ContactController;
use Modules\Frontend\Http\CrawlerController;
use Modules\Frontend\Http\FrontendController;
use Modules\Frontend\Http\MessageController;
use Modules\Frontend\Http\PreviewController;
use Modules\Frontend\Http\SiteController;
use Modules\Frontend\Http\StartController;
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
    Route::get('/llms.txt', [CrawlerController::class, 'llms'])->name('frontend.llms');
    // A file of that name in public/ wins, since the web server sends it.
    Route::get('/robots.txt', [CrawlerController::class, 'robots'])->name('frontend.robots');
    Route::get('/sitemap.xml', [CrawlerController::class, 'sitemap'])->name('frontend.sitemap');
    Route::get('/sitemap.{name}.xml', [CrawlerController::class, 'sitemapFile'])->where('name', '[a-z0-9.-]+')->name('frontend.sitemap.file');
    Route::fallback([FrontendController::class, 'show'])->name('frontend.page');
});

// What the contact form sends. No session, cookies or CSRF here either, and no
// redirect to the main domain, which would lose what was typed. No page can have
// this address, since an address holds no underscore.
Route::post('/_contact', ContactController::class)->middleware(ResolveSite::class)->name('frontend.contact');
Route::get('/_contact', [ContactController::class, 'show'])->middleware(ResolveSite::class)->name('frontend.contact.back');

// Saving the Website page. The page itself is one the module lists, so StarSystem
// shows it.
Route::middleware(['module-admin', 'can:frontend.update'])
    ->put('admin/pages/frontend/site', [SiteController::class, 'update'])
    ->name('frontend.site.update');

// A saved entry drawn as a page of the site, drafts too.
Route::middleware(['module-admin', RefuseDeletingModel::class, 'can:'.Ability::ENTRIES_VIEW.',model'])
    ->get('admin/pages/frontend/preview/{model}/{entry}', PreviewController::class)
    ->whereNumber(['model', 'entry'])
    ->name('frontend.preview');

// The starter site the dashboard offers on a site with no models.
Route::middleware(['module-admin', 'can:frontend.update'])->group(function () {
    Route::post('admin/pages/frontend/start', [StartController::class, 'store'])->middleware('throttle:60,1')->name('frontend.start');
    Route::delete('admin/pages/frontend/start', [StartController::class, 'destroy'])->name('frontend.start.close');
});

// A first draft of more pages, once the starter site is made. One request to
// the provider for each, since a whole site in one answer would take longer
// than many hosts let a request run.
Route::middleware(['module-admin', 'can:frontend.update'])->prefix('admin/pages/frontend/start')->group(function () {
    Route::middleware(['can:'.Ability::AI_USE, 'throttle:20,1,ai-help'])->group(function () {
        Route::post('plan', [StartController::class, 'plan'])->name('frontend.start.plan');
        Route::post('page', [StartController::class, 'page'])->name('frontend.start.page');
    });
    Route::post('save', [StartController::class, 'save'])->middleware('throttle:60,1')->name('frontend.start.save');
});

// What the Messages page does with what visitors sent.
Route::middleware(['module-admin', 'can:frontend.messages'])->prefix('admin/pages/frontend/messages')->group(function () {
    Route::post('read', [MessageController::class, 'readAll'])->name('frontend.messages.read-all');
    Route::post('{message}/read', [MessageController::class, 'read'])->whereNumber('message')->name('frontend.messages.read');
    Route::delete('{message}', [MessageController::class, 'destroy'])->whereNumber('message')->name('frontend.messages.destroy');
});
