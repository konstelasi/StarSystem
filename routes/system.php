<?php

use App\Http\Controllers\HomeController;
use App\Http\Controllers\System\TickController;
use App\Http\Middleware\ResolveSite;
use Illuminate\Support\Facades\Route;

// Loaded after every other route. The install-wide endpoints have no session,
// no site and no CSRF.
Route::match(['get', 'post'], '/_system/tick', TickController::class)
    ->middleware('throttle:6,1')
    ->name('system.tick');

// The page at "/" on a site that shows none of its own. A route added later
// replaces an earlier one for the same address, so this one is added only
// when nothing else answers there. Without a session, so it sets no cookie.
if (! array_key_exists('/', Route::getRoutes()->get('GET'))) {
    Route::get('/', HomeController::class)->middleware(ResolveSite::class)->name('home');
}
