<?php

namespace App\Http\Controllers\Admin;

use App\Activity\ActivityAction;
use App\Activity\InstallLog;
use App\Health\ScheduleAddresses;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use RuntimeException;

class TickSecretController extends Controller
{
    public function __invoke(ScheduleAddresses $addresses, InstallLog $log): RedirectResponse
    {
        try {
            $addresses->renew();
        } catch (RuntimeException $e) {
            report($e);
            Inertia::flash('toast', ['type' => 'error', 'message' => 'The .env file on the server can\'t be written, so the address was not changed.']);

            return back();
        }

        $log->record(ActivityAction::INSTALL_TICK_RENEWED);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'The address has a new secret. Update your scheduling service.']);

        return back();
    }
}
