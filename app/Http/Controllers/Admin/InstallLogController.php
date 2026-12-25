<?php

namespace App\Http\Controllers\Admin;

use App\Activity\ActivityRow;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What happened to the install as a whole, newest first, for its owner.
 *
 * "Load more" works as on the Activity page.
 */
class InstallLogController extends Controller
{
    private const PAGE_SIZE = 50;

    public function __invoke(Request $request): Response
    {
        $cursor = $request->integer('cursor') ?: null;

        // Past the site scope, to the rows that belong to none.
        $rows = Activity::withoutGlobalScopes()
            ->whereNull('tenant_id')
            ->when($cursor !== null, fn ($query) => $query->where('id', '<', $cursor))
            ->orderByDesc('id')
            ->limit(self::PAGE_SIZE + 1)
            ->get();

        $more = $rows->count() > self::PAGE_SIZE;
        $rows = $rows->take(self::PAGE_SIZE);

        return Inertia::render('admin/InstallLog', [
            'rows' => Inertia::merge($rows->map(fn (Activity $row) => ActivityRow::from($row))->values()),
            'nextCursor' => $more ? (string) $rows->last()->id : null,
        ]);
    }
}
