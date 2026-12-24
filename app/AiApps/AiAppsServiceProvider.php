<?php

namespace App\AiApps;

use App\AiApps\Protocol\McpServer;
use App\Update\Updater;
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
    }
}
