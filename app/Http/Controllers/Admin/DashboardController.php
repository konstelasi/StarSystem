<?php

namespace App\Http\Controllers\Admin;

use App\Dashboard\NextSteps;
use App\Entries\EntryProposals;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Slots\DashboardSlot;
use App\Slots\SlotRenderer;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, SlotRenderer $slots, NextSteps $steps, EntryProposals $proposals): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Dashboard', [
            'hookSlots' => ['dashboard' => $slots->render(new DashboardSlot, $user)],
            'steps' => $steps->for($user),
            'proposals' => $proposals->waitingFor($user),
        ]);
    }
}
