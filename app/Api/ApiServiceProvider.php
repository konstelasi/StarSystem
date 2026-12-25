<?php

namespace App\Api;

use App\Api\Http\ApiHeaders;
use Illuminate\Console\Scheduling\Schedule;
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

        if ($this->app->runningInConsole()) {
            // A closure, not Schedule::command(): that starts a child process
            // through proc_open, which many shared hosts disable.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->call(function (RepeatMarks $repeats, RateLimits $limits) {
                    $repeats->prune();
                    $limits->prune();
                })->name('api:prune')->dailyAt('04:07');
            });
        }

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->group(base_path('routes/api.php'));
        }
    }
}
