<?php

namespace App\Webhooks;

use App\Entries\EntryWritten;
use App\Files\File;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class WebhooksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ChangeLog::class);
    }

    /**
     * Load the Webhooks page's routes into the web group, listen to every
     * write, and retry failed calls with the other background work.
     */
    public function boot(): void
    {
        // Late, after whatever a module's listener changes about the entry.
        EntryWritten::listen(fn (EntryWritten $event) => $this->app->make(ChangeLog::class)->note($event), 100);

        $this->listenToFiles();

        // A queue worker runs for long, so what a job changed is stored when
        // the job ends and goes out with the next send. A job run at once
        // belongs to the request, which ends by itself.
        Event::listen(JobProcessed::class, function (JobProcessed $event) {
            if ($event->connectionName !== 'sync') {
                rescue(fn () => $this->app->make(ChangeLog::class)->flush());
            }
        });

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(base_path('routes/webhooks.php'));
        }

        if ($this->app->runningInConsole()) {
            // A closure, not Schedule::command(): that starts a child process
            // through proc_open, which many shared hosts disable.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->call(fn (WebhookSender $sender) => $sender->sendDue(10))
                    ->name('webhooks:send')
                    ->everyMinute()
                    ->withoutOverlapping(5);
            });
        }
    }

    /**
     * What a published entry shows of a file is its name and alt text, and
     * whether it is there at all. Telling never fails the change itself.
     */
    private function listenToFiles(): void
    {
        $tell = fn (File $file) => rescue(fn () => $this->app->make(ChangeLog::class)->file($file));

        File::updated(function (File $file) use ($tell) {
            if ($file->wasChanged(['original_name', 'alt', 'mime', 'size', 'width', 'height'])) {
                $tell($file);
            }
        });
        File::restored($tell);
        // Removing one from the trash for good changes nothing anyone sees.
        File::deleted(function (File $file) use ($tell) {
            if (! $file->isForceDeleting()) {
                $tell($file);
            }
        });
    }
}
