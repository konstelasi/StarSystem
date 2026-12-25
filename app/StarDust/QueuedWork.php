<?php

namespace App\StarDust;

use App\Sites\CurrentSite;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Works through the queue for a limited time. The scheduler, the secret
 * address and the Health page button all come here, and one lock keeps them
 * from working side by side. That also keeps a job which outlasts the
 * queue's retry time from being taken again while the first is still on it.
 */
class QueuedWork
{
    public const LOCK = 'background-work:queue';

    /**
     * How long the lock outlives a process the host has killed.
     */
    private const LOCK_SECONDS = 300;

    /**
     * A web request with less than this left starts no job, since the host
     * could cut the job off and Laravel would then count it as failed.
     */
    private const LEAST_SECONDS = 5;

    public function __construct(private readonly TickPause $pause) {}

    /**
     * Take jobs until none are left or the time is up. A job under way is
     * never stopped for time; it finishes and no further one starts.
     *
     * @param  array<string, mixed>  $options  Further options for queue:work.
     */
    public function run(int $seconds, array $options = []): void
    {
        // To queue:work, no time at all means no limit.
        if ($seconds < 1 || $this->pause->active() || app()->isDownForMaintenance()) {
            return;
        }

        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            Artisan::call('queue:work', ['--stop-when-empty' => true, '--max-time' => $seconds, ...$options]);
        } catch (Throwable $e) {
            // A failing job is handled by the worker itself. This is the
            // queue being out of reach, which mustn't fail the whole run.
            report($e);
        } finally {
            $lock->release();
        }
    }

    /**
     * The same inside a web request, with what is left of its time.
     */
    public function runInRequest(int $seconds): void
    {
        if ($seconds < self::LEAST_SECONDS) {
            return;
        }

        // A long job finishes rather than dying at PHP's own limit.
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        // The worker drops the request's current site before each job, as a
        // job from cron has none, and the request needs its own back.
        $site = app(CurrentSite::class);

        try {
            // No alarm per job: it would end the web server's process.
            $this->run($seconds, ['--timeout' => 0]);
        } finally {
            app()->instance(CurrentSite::class, $site);
        }
    }

    public function waiting(): int
    {
        return Queue::pendingSize();
    }
}
