<?php

namespace App\Api;

use App\Api\Http\ApiHeaders;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ApiServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Around the whole kernel, so a page that says the site is being
        // updated has the API's headers too.
        $this->app->make(Kernel::class)->prependMiddleware(ApiHeaders::class);

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->group(base_path('routes/api.php'));
        }
    }
}
