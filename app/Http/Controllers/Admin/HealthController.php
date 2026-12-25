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
            // The caller's address, when it passed this request on for someone and isn't
            // trusted to. Only the install owner can name it in .env.
            'unnamedProxy' => $request->user()->is_install_owner && $request->headers->has('X-Forwarded-For') && ! $request->isFromTrustedProxy()
                ? $request->ip()
                : null,
            // The address carries a secret, so only the install owner gets it.
            'schedule' => $request->user()->is_install_owner
                ? ['cron' => $addresses->cron(), 'tickUrl' => $addresses->tickUrl()]
                : null,
        ]);
    }
}
