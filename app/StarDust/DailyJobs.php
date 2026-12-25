<?php

namespace App\StarDust;

use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Clean-up that has to happen about once a day. It isn't tied to a minute,
 * because a host's cron may come every quarter of an hour and some hosts
 * only fetch a URL, so every scheduled run and every tick URL call asks
 * whether a job is still owed today.
 */
class DailyJobs
{
    /**
     * @var array<string, Closure>
     */
    private array $jobs = [];

    public function __construct(private readonly TickPause $pause) {}

    public function add(string $name, Closure $job): void
    {
        $this->jobs[$name] = $job;
    }

    /**
     * Run one job that hasn't run today, so a single call stays short.
     * Returns its name, or null when there is none or work is paused,
     * which keeps clean-up out of the middle of an update.
     */
    public function runNext(): ?string
    {
        if ($this->pause->active() || $this->jobs === []) {
            return null;
        }

        // Another one goes first each day, so a host that calls only once a
        // day still gets to all of them.
        $names = array_keys($this->jobs);
        $first = now()->dayOfYear % count($names);

        foreach ([...array_slice($names, $first), ...array_slice($names, 0, $first)] as $name) {
            // add() only succeeds once, so two overlapping runs never take
            // the same job.
            if (! Cache::add('daily:'.$name.':'.now()->toDateString(), true, now()->addDays(2))) {
                continue;
            }

            try {
                ($this->jobs[$name])();
            } catch (Throwable $e) {
                report($e);
            }

            return $name;
        }

        return null;
    }
}
