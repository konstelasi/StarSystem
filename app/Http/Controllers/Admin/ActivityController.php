<?php

namespace App\Http\Controllers\Admin;

use App\Activity\ActivityAction;
use App\Activity\ActivityCsv;
use App\Activity\ActivityFilters;
use App\Activity\ActivityRow;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\SiteUser;
use App\Models\User;
use App\Settings\KeepingTimes;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What people did on this site, newest first.
 *
 * "Load more" asks for the next page with `cursor`, the id of the last row
 * it was given, and the client appends it, since `rows` is a merge prop.
 */
class ActivityController extends Controller
{
    private const PAGE_SIZE = 50;

    public function __invoke(Request $request, KeepingTimes $keeping): Response
    {
        $filters = ActivityFilters::from($request);
        $cursor = $request->integer('cursor') ?: null;

        $rows = $filters->query()
            ->when($cursor !== null, fn ($query) => $query->where('id', '<', $cursor))
            ->orderByDesc('id')
            ->limit(self::PAGE_SIZE + 1)
            ->get();

        $more = $rows->count() > self::PAGE_SIZE;
        $rows = $rows->take(self::PAGE_SIZE);

        return Inertia::render('admin/activity/Index', [
            'rows' => Inertia::merge($rows->map(fn (Activity $row) => ActivityRow::from($row))->values()),
            'nextCursor' => $more ? (string) $rows->last()->id : null,
            'filters' => $filters->toArray(),
            'people' => $this->people(),
            'groups' => array_keys(ActivityAction::groups()),
            'keepDays' => $keeping->activityDays(),
        ]);
    }

    /**
     * The filtered rows as a CSV file. Rows are read and sent a few hundred
     * at a time, so a year of them fits a small host's memory.
     */
    public function export(Request $request): StreamedResponse
    {
        $query = ActivityFilters::from($request)->query();

        return response()->streamDownload(function () use ($query) {
            echo ActivityCsv::headings();

            foreach ($query->lazyByIdDesc(500) as $row) {
                echo ActivityCsv::row($row);
            }
        }, 'activity-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The people to pick from: everyone with access to this site, and the
     * install owner, who has it without a membership.
     *
     * @return list<array{id: int, name: string}>
     */
    private function people(): array
    {
        $users = User::query()
            ->whereIn('id', SiteUser::query()->select('user_id'))
            ->orWhere('is_install_owner', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        return array_values($users->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name])->all());
    }
}
