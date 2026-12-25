<?php

namespace App\Files;

use App\Entries\EntryWritten;
use App\Files\Console\PurgeTrashCommand;
use App\StarDust\DailyJobs;
use Illuminate\Support\ServiceProvider;

class FilesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // A disk of its own, rooted outside public/, unless the install
        // defines one in config/filesystems.php.
        $disk = config()->string('files.disk');

        if (config("filesystems.disks.{$disk}") === null) {
            config(["filesystems.disks.{$disk}" => [
                'driver' => 'local',
                'root' => config()->string('files.root'),
                'visibility' => 'private',
                'throw' => true,
                'report' => false,
            ]]);
        }

        // Scoped like CurrentSite, which it reads.
        $this->app->scoped(FileStore::class);
        $this->app->scoped(PictureSizes::class);
        $this->app->singleton(FileTypePolicy::class);
        $this->app->singleton(UploadLimits::class);
    }

    public function boot(): void
    {
        // Registered before routes/web.php, so a catch-all page route there
        // can never shadow /files.
        $this->loadRoutesFrom(base_path('routes/files.php'));

        EntryWritten::listen(fn (EntryWritten $event) => app(FileUses::class)->record($event));

        $this->callAfterResolving(DailyJobs::class, fn (DailyJobs $jobs) => $jobs->add(
            'files:purge-trash',
            fn () => app(TrashPurger::class)->purge(),
        ));

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeTrashCommand::class]);
        }
    }
}
