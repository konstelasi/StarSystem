<?php

namespace App\StarDust;

use App\Models\TickRun;
use App\StarDust\Console\BootstrapCommand;
use App\StarDust\Console\DaemonCommand;
use App\StarDust\Console\TickCommand;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use StarDust\StarDust;

class StarDustServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(StarDustFactory::class);

        // Lazy on purpose: Config takes an open PDO, so building the engine
        // eagerly would open a second database connection on every request,
        // and shared hosts cap connections per account.
        $this->app->singleton(StarDust::class, fn (Application $app) => $app->make(StarDustFactory::class)->make());

        $this->app->singleton(StarDustService::class);
        $this->app->singleton(TickRunner::class);
        $this->app->singleton(TickPause::class);
        $this->app->singleton(DailyJobs::class);
    }

    public function boot(): void
    {
        $this->callAfterResolving(DailyJobs::class, fn (DailyJobs $jobs) => $jobs->add('ticks:prune', $this->pruneTickRuns(...)));

        if ($this->app->runningInConsole()) {
            $this->commands([
                BootstrapCommand::class,
                TickCommand::class,
                DaemonCommand::class,
            ]);
        }
    }

    /**
     * A cron line every minute adds half a million rows a year, and the
     * health page reads only the latest. One run deletes at most 20,000.
     */
    private function pruneTickRuns(): void
    {
        for ($batch = 0; $batch < 20; $batch++) {
            $ids = TickRun::query()->where('started_at', '<', now()->subDays(30))->orderBy('id')->limit(1000)->pluck('id');

            if ($ids->isEmpty()) {
                return;
            }

            TickRun::query()->whereIn('id', $ids)->delete();
        }
    }
}
