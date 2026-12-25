<?php

namespace App\Http\Controllers\Admin;

use App\Health\HealthReport;
use App\Health\ScheduleAddresses;
use App\Http\Controllers\Controller;
use App\Settings\KeepingTimes;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HealthController extends Controller
{
    public function __invoke(Request $request, HealthReport $report, ScheduleAddresses $addresses, KeepingTimes $keeping): Response
    {
        return Inertia::render('admin/Health', [
            ...$report->toArray($request->user()->is_install_owner === true),
            'trashDays' => $keeping->entryTrashDays(),
            // The address carries a secret, so only the install owner gets it.
            'schedule' => $request->user()->is_install_owner
                ? ['cron' => $addresses->cron(), 'tickUrl' => $addresses->tickUrl()]
                : null,
        ]);
    }
}
