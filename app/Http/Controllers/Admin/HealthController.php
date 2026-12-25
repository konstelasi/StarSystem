<?php

namespace App\Http\Controllers\Admin;

use App\Health\HealthReport;
use App\Http\Controllers\Controller;
use App\Settings\KeepingTimes;
use Inertia\Inertia;
use Inertia\Response;

class HealthController extends Controller
{
    public function __invoke(HealthReport $report, KeepingTimes $keeping): Response
    {
        return Inertia::render('admin/Health', [
            ...$report->toArray(),
            'trashDays' => $keeping->entryTrashDays(),
        ]);
    }
}
