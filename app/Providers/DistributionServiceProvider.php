<?php

namespace App\Providers;

use App\Install\Http\RedirectToInstaller;
use App\Install\Installation;
use App\Modules\ModuleManager;
use App\StarDust\TickPause;
use App\Update\CompatibilityReport;
use App\Update\Http\ConfirmNewVersion;
use App\Update\MigrationRunner;
use App\Update\ReleaseFeed;
use App\Update\Updater;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\ServiceProvider;

/**
 * Getting StarSystem onto a shared host whose owner has no shell, and
 * keeping it current there: the web installer and the updater.
 */
class DistributionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Installation::class);

        $this->app->bind(Updater::class, fn ($app) => new Updater(
            base_path(),
            storage_path('app/update'),
            $app->make(TickPause::class),
            $app->make(MigrationRunner::class),
        ));

        $this->app->bind(CompatibilityReport::class, fn ($app) => new CompatibilityReport(
            base_path(),
            $app->make(ModuleManager::class),
        ));

        // The note is outside the work folder, because every update empties
        // that and a cut migration must still be known to the next one.
        $this->app->bind(MigrationRunner::class, fn ($app) => new MigrationRunner(
            $app->make('migrator'),
            storage_path('app/migrating.json'),
        ));

        $this->app->bind(ConfirmNewVersion::class, fn () => new ConfirmNewVersion(storage_path('app/update/trial')));

        // Beside the updater's work folder and not in it, because every
        // update empties that.
        $this->app->bind(ReleaseFeed::class, fn () => new ReleaseFeed(storage_path('app/update-feed-seen.json')));
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/install.php'));

        // Global, ahead of the web group, whose cookie middleware throws
        // before anything else can run while APP_KEY is empty.
        $this->app->make(HttpKernel::class)->prependMiddleware(RedirectToInstaller::class);

        // Outermost, so it sees the status of whatever the request ended as.
        $this->app->make(HttpKernel::class)->prependMiddleware(ConfirmNewVersion::class);
    }
}
