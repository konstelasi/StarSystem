<?php

namespace App\Activity;

use App\Activity\Console\PruneActivityCommand;
use App\StarDust\DailyJobs;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class ActivityServiceProvider extends ServiceProvider
{
    /**
     * Log sign-ins and two-factor changes, and delete old rows daily.
     */
    public function boot(): void
    {
        Event::subscribe(RecordAuthEvents::class);

        $this->callAfterResolving(DailyJobs::class, fn (DailyJobs $jobs) => $jobs->add(
            'activity:prune',
            fn () => app(ActivityPruner::class)->prune(),
        ));

        if ($this->app->runningInConsole()) {
            $this->commands([PruneActivityCommand::class]);
        }
    }
}
