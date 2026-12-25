<?php

namespace App\Providers;

use App\Entries\Console\PurgeTrashCommand;
use App\Entries\TrashPurger;
use App\StarDust\DailyJobs;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class EntriesServiceProvider extends ServiceProvider
{
    /**
     * Load the entries admin's routes into the web group, and empty the
     * trash daily.
     */
    public function boot(): void
    {
        $this->callAfterResolving(DailyJobs::class, fn (DailyJobs $jobs) => $jobs->add(
            'entries:purge-trash',
            fn () => app(TrashPurger::class)->purge(),
        ));

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeTrashCommand::class]);
        }

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(base_path('routes/entries.php'));
        }
    }
}
