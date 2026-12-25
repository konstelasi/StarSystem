<?php

namespace App\Http\Controllers\Admin;

use App\Activity\ActivityAction;
use App\Activity\InstallLog;
use App\Http\Controllers\Controller;
use App\Settings\KeepingTimes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The install owner's two keeping times. Each serves every site.
 */
class KeepingTimeController extends Controller
{
    public function __construct(
        private readonly KeepingTimes $keeping,
        private readonly InstallLog $log,
    ) {}

    public function activity(Request $request): RedirectResponse
    {
        $days = $request->validate(['days' => ['required', 'integer', 'between:0,36500']])['days'];

        $this->keeping->keepActivity((int) $days);
        $this->log->record(ActivityAction::INSTALL_KEEPING_CHANGED, with: ['what' => 'activity', 'days' => (int) $days]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Keeping time saved.']);

        return to_route('admin.activity');
    }

    public function trash(Request $request): RedirectResponse
    {
        $days = $request->validate(['days' => ['required', 'integer', 'between:1,36500']])['days'];

        $this->keeping->keepTrash((int) $days);
        $this->log->record(ActivityAction::INSTALL_KEEPING_CHANGED, with: ['what' => 'trash', 'days' => (int) $days]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Trash keeping time saved.']);

        return to_route('admin.health');
    }
}
