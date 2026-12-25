<?php

namespace App\Providers;

use App\Import\WordPress\AbandonedImports;
use App\Models\WordPressImport;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ImportServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // An import in a URL is one of the current site's, since the model
        // is scoped to it. Another site's is a 404.
        Route::model('import', WordPressImport::class);

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(base_path('routes/imports.php'));
        }

        if ($this->app->runningInConsole()) {
            // A closure, not Schedule::command(): that starts a child process
            // through proc_open, which many shared hosts disable.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->call(fn (AbandonedImports $imports) => $imports->step())
                    ->name('wordpress:import')
                    ->everyMinute()
                    ->withoutOverlapping(5);
            });
        }
    }
}
