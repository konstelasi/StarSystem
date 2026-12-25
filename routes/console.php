<?php

use App\StarDust\DailyJobs;
use App\StarDust\QueuedWork;
use App\StarDust\TickPause;
use App\StarDust\TickRunner;
use Illuminate\Support\Facades\Schedule;

/*
| On the shared profile, one cron line (`php artisan schedule:run` every
| minute) or the secret tick URL drives all background work. The server
| profile runs StarDust's daemons and a real queue worker instead.
|
| Both jobs run inside the schedule:run process. Schedule::command() and
| runInBackground() would start child processes through proc_open, which
| many shared hosts disable. The tick's budget plus the queue's max time
| stay inside one minute.
|
| The daily clean-up jobs hang on every run rather than on an hour of the
| day, since a host's cron may come every quarter of an hour and miss any
| given minute.
|
| The secret URL and the Health page button work through queued jobs too,
| behind the same lock as the scheduled worker.
|
| While the tick is paused (an update is swapping files), the tick still
| runs so it can record the pause, and queued jobs wait.
*/

Schedule::call(fn (DailyJobs $jobs) => $jobs->runNext())
    ->name('daily-jobs')
    ->everyMinute()
    ->withoutOverlapping(5);

if (config('stardust.profile') === 'shared') {
    Schedule::call(fn (TickRunner $runner) => $runner->run('cron'))
        ->name('stardust:tick')
        ->everyMinute()
        ->withoutOverlapping(5);

    Schedule::call(fn (QueuedWork $queued) => $queued->run((int) config('stardust.tick.queue_seconds')))
        ->name('queue:work')
        ->everyMinute()
        ->skip(fn (TickPause $pause) => $pause->active())
        ->withoutOverlapping(5);
}
