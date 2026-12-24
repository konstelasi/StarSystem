<?php

use App\Api\Http\UnknownAddressController;
use Illuminate\Support\Facades\Route;

// The content API, loaded by ApiServiceProvider. No session, cookies or CSRF.
// Each request says who it is with a key, or is nobody in particular.

// Asked last, for every other address and method under /api, after routes a
// module adds too.
Route::any('/api/{address?}', UnknownAddressController::class)->where('address', '.*')->fallback()->name('api.unknown');
