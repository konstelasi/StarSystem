<?php

namespace App\Http\Controllers\Admin;

use App\Activity\ActivityAction;
use App\Activity\InstallLog;
use App\Backup\LastCopy;
use App\Http\Controllers\Controller;
use App\Update\CompatibilityReport;
use App\Update\ReleaseFeed;
use App\Update\UpdateException;
use App\Update\Updater;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The updates page, and the step endpoint its script calls until the
 * update is done.
 *
 * The step and retry endpoints answer plain JSON rather than Inertia
 * pages, because after the swap they're served by the new version while
 * the open page still runs the old version's script. Their URLs and
 * response shape are part of the contract described on Updater.
 */
class UpdateController extends Controller
{
    public function __construct(
        private readonly Updater $updater,
        private readonly ReleaseFeed $feed,
        private readonly InstallLog $log,
        private readonly CompatibilityReport $compatibility,
    ) {}

    public function show(LastCopy $lastCopy): Response
    {
        $latest = $this->feed->latest();
        $current = $this->updater->currentVersion();
        $available = $latest['release']?->newerThan($current) ?? false;
        $composerModules = $this->updater->composerModules();

        return Inertia::render('admin/Updates', [
            'current' => $current,
            'latest' => [
                'release' => $latest['release'] ? [
                    ...Arr::only($latest['release']->toArray(), ['version', 'published_at']),
                    'notes_url' => $latest['release']->notesUrl(),
                ] : null,
                'error' => $latest['error'],
                'warning' => $latest['warning'],
                'checkedAt' => $latest['checkedAt'],
            ],
            'available' => $available,
            // Not while an update runs, when the database is changing.
            'incompatible' => $available && ! $this->updater->running() ? $this->compatibility->for($latest['release']->version, $composerModules === []) : [],
            'composerModules' => $composerModules,
            'state' => $this->present($this->updater->state()),
            'steps' => ['update' => Updater::STEPS, 'rollback' => Updater::ROLLBACK_STEPS],
            'lastCopy' => $lastCopy->state(),
        ]);
    }

    public function check(): RedirectResponse
    {
        $this->feed->latest(fresh: true);

        return to_route('admin.updates');
    }

    public function start(Request $request): RedirectResponse
    {
        $request->validate(
            ['version' => ['required', 'string'], 'exported' => ['accepted']],
            ['exported.accepted' => 'Tick the box to say you have a copy of the database before updating.'],
        );

        $release = $this->feed->latest()['release'];

        // The page offered one version; if the feed has moved on since,
        // the owner should see the new one before agreeing to it.
        if ($release === null || $release->version !== $request->string('version')->toString()) {
            return to_route('admin.updates')->withErrors(['update' => 'A different version is available now. Check the page again before updating.']);
        }

        try {
            $this->updater->start($release);
        } catch (UpdateException $e) {
            return to_route('admin.updates')->withErrors(['update' => $e->getMessage()]);
        }

        $this->log->record(ActivityAction::INSTALL_UPDATE_STARTED, null, ['from' => $this->updater->currentVersion(), 'to' => $release->version]);

        return to_route('admin.updates');
    }

    public function step(): JsonResponse
    {
        $before = $this->updater->state()['status'] ?? null;
        $result = $this->updater->step();
        $this->recordOutcome($before, $result['state']);

        return $this->json($result['state'], $result['busy']);
    }

    public function retry(): JsonResponse
    {
        $before = $this->updater->state()['status'] ?? null;
        $state = $this->updater->retry();
        $this->recordOutcome($before, $state);

        return $this->json($state, false);
    }

    /**
     * Logs an update the moment it ends, whichever way it went.
     *
     * @param  array<string, mixed>|null  $state
     */
    private function recordOutcome(?string $before, ?array $state): void
    {
        $status = $state['status'] ?? null;
        $action = match ($status) {
            'done' => ActivityAction::INSTALL_UPDATE_FINISHED,
            'rolled_back', 'failed' => ActivityAction::INSTALL_UPDATE_FAILED,
            default => null,
        };

        if ($action !== null && $status !== $before) {
            $this->log->record($action, null, ['from' => $state['from'] ?? null, 'to' => $state['to']['version'] ?? null]);
        }
    }

    /**
     * @param  array<string, mixed>|null  $state
     */
    private function json(?array $state, bool $busy): JsonResponse
    {
        $response = response()->json(['state' => $this->present($state), 'busy' => $busy]);

        if (($cookie = $this->updater->bypassCookie()) !== null) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>|null  $state
     * @return array<string, mixed>|null
     */
    private function present(?array $state): ?array
    {
        return $state === null ? null : [
            ...Arr::only($state, ['status', 'mode', 'step', 'from', 'waiting', 'downloaded', 'download_size', 'error', 'failed_step', 'rollback_error', 'started_at', 'finished_at']),
            'to' => $state['to']['version'] ?? null,
            'database_changed' => $state['database_changed'] ?? false,
            'kept' => $state['kept'] ?? [],
            'set_aside' => $state['set_aside'] ?? [],
        ];
    }
}
