<?php

namespace App\AiApps;

use App\AiApps\Protocol\McpServer;
use App\AiApps\SignIn\ConnectCodes;
use App\AiApps\Tools\SaveLog;
use App\Update\Updater;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class AiAppsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(McpServer::class, fn () => new McpServer($this->app->make(Updater::class)->currentVersion()));
    }

    public function boot(): void
    {
        // Registered before routes/web.php, so a catch-all page route there
        // can never shadow these addresses.
        $this->loadRoutesFrom(base_path('routes/ai-apps.php'));

        if ($this->app->runningInConsole()) {
            // A code's age is checked when it is used, so an install without a
            // schedule only keeps more rows.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->call(fn (ConnectCodes $codes) => $codes->prune())
                    ->name('ai-apps:prune-codes')
                    ->dailyAt('03:47');
                $schedule->call(fn (SaveLog $log) => $log->prune())
                    ->name('ai-apps:prune-saves')
                    ->dailyAt('03:52');
            });
        }
    }
}
