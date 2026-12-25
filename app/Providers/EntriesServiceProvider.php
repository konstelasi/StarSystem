<?php

namespace App\Providers;

use App\Entries\Console\PruneVersionsCommand;
use App\Entries\Console\PurgeTrashCommand;
use App\Entries\EntryProposals;
use App\Entries\HtmlCleaner;
use App\Entries\TrashPurger;
use App\Entries\VersionPruner;
use App\StarDust\DailyJobs;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class EntriesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(HtmlCleaner::class);
    }

    /**
     * Load the entries admin's routes into the web group, and empty the
     * trash and remove old versions and proposals daily.
     */
    public function boot(): void
    {
        $this->callAfterResolving(DailyJobs::class, fn (DailyJobs $jobs) => $jobs->add(
            'entries:purge-trash',
            fn () => app(TrashPurger::class)->purge(),
        ));

        $this->callAfterResolving(DailyJobs::class, fn (DailyJobs $jobs) => $jobs->add(
            'entries:prune-versions',
            fn () => app(VersionPruner::class)->prune(),
        ));

        $this->callAfterResolving(DailyJobs::class, fn (DailyJobs $jobs) => $jobs->add(
            'entries:prune-proposals',
            fn () => app(EntryProposals::class)->prune(),
        ));

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeTrashCommand::class, PruneVersionsCommand::class]);
        }

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(base_path('routes/entries.php'));
        }
    }
}
