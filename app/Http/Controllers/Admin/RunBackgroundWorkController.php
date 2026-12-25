<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TickRun;
use App\StarDust\DailyJobs;
use App\StarDust\QueuedWork;
use App\StarDust\TickRunner;
use App\Webhooks\WebhookSender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Inertia\Inertia;
use PDOException;
use StarDust\Daemon\TickStopReason;

/**
 * One round of background work, started by hand from the Health page. It
 * goes through the same runner as the schedule, so StarDust's lock keeps
 * the two from working side by side. It isn't written to the install log,
 * since the run is listed on the Health page and changes no setting.
 */
class RunBackgroundWorkController extends Controller
{
    /**
     * Short, because the person waits for the page and shared hosts cut
     * long requests off.
     */
    private const SECONDS = 15;

    public function __invoke(TickRunner $runner, QueuedWork $queued, DailyJobs $daily, WebhookSender $webhooks): RedirectResponse
    {
        abort_if(config('stardust.profile') === 'server', 409, 'This server keeps programs running for the background work.');

        // Finish the run even if the person leaves the page.
        ignore_user_abort(true);

        $budget = min(self::SECONDS, (int) config('stardust.tick.url_budget'));
        $started = microtime(true);
        $run = $runner->run('manual', $budget);

        if ($run->stop_reason !== TickStopReason::LOCK_CONTENDED->value) {
            $queued->runInRequest((int) ($budget - (microtime(true) - $started)));
            $daily->runNext();
            $webhooks->sendDue(5);
        }

        Inertia::flash('toast', $this->result($run, $queued->waiting() > 0));

        return back();
    }

    /**
     * The exception's message is left out, as it can carry paths and SQL.
     * The list of runs on the page has it.
     *
     * @return array{type: string, message: string}
     */
    private function result(TickRun $run, bool $jobsWaiting): array
    {
        if ($run->error !== null) {
            $reason = is_a(Str::before($run->error, ': '), PDOException::class, true)
                ? 'the database reported a problem'
                : 'something went wrong on the server';

            return ['type' => 'error', 'message' => "Background work failed because {$reason}. The full message is in the list of recent runs."];
        }

        return match ($run->stop_reason) {
            TickRunner::STOP_PAUSED => ['type' => 'warning', 'message' => 'Background work is paused while StarSystem updates itself. Try again when the update has finished.'],
            TickStopReason::LOCK_CONTENDED->value => ['type' => 'info', 'message' => 'Background work is already running, so nothing new was started.'],
            TickStopReason::IDLE->value => $jobsWaiting ? $this->more() : ['type' => 'success', 'message' => 'Done. Nothing is left waiting.'],
            default => $this->more(),
        };
    }

    /**
     * @return array{type: string, message: string}
     */
    private function more(): array
    {
        return ['type' => 'info', 'message' => 'There is still more to do. Press the button again to carry on.'];
    }
}
