<?php

namespace App\Http\Controllers\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\CheckedRestore;
use App\Entries\EntryManager;
use App\Http\Controllers\Controller;
use App\Models\SchemaModel;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use StarDust\Read\Entry;

/**
 * One action on the entries ticked in a list. Each entry is asked about as if
 * it were the only one: those that can't be done are left as they are, and the
 * message says how many and why.
 */
class EntryBulkController extends Controller
{
    private const DENIED = "Your role doesn't allow it for that entry";

    private const BUSY = 'Someone else was saving it';

    private const NOT_TRIED = 'It was not tried, because others were saving entries';

    private const GONE = 'It is no longer there';

    /** How many entries may keep the request waiting, since a host cuts a long one off. */
    private const MOST_WAITS = 2;

    public function __construct(
        private readonly EntryManager $entries,
        private readonly SiteAccess $access,
        private readonly CheckedRestore $restores,
    ) {}

    public function trash(Request $request, SchemaModel $model): RedirectResponse
    {
        $by = $this->user($request);

        [$done, $left] = $this->each($request, $model, Ability::ENTRIES_TRASH, function (Entry $entry) use ($model, $by) {
            if (! $this->entries->isTrashed($entry)) {
                $this->entries->trash($model, $entry, $by->id);
            }

            return null;
        });

        return $this->report($model, $done, $left, 'moved to the trash');
    }

    public function restore(Request $request, SchemaModel $model): RedirectResponse
    {
        $by = $this->user($request);
        $drafts = $emptied = 0;

        [$done, $left] = $this->each($request, $model, Ability::ENTRIES_RESTORE, function (Entry $entry) use ($model, $by, &$drafts, &$emptied) {
            if (! $this->entries->isTrashed($entry)) {
                return null;
            }

            $restored = $this->restores->restore($model, $entry->id, $by);

            if ($restored === null) {
                return self::GONE;
            }

            if (is_string($restored)) {
                return rtrim($restored, '.');
            }

            $drafts += (int) $restored->asDraft;
            $emptied += (int) ($restored->left !== []);

            return null;
        });

        $also = [
            ...($drafts === 0 ? [] : [($drafts === 1 ? '1 came back as a draft' : "{$drafts} came back as drafts").', because you may not publish entries of this model.']),
            ...($emptied === 0 ? [] : [($emptied === 1 ? '1 entry has a field' : "{$emptied} entries have fields")." that is empty now, because an old value no longer fits. The entry's history still holds it."]),
        ];

        return $this->report($model, $done, $left, 'restored', $also);
    }

    public function destroy(Request $request, SchemaModel $model): RedirectResponse
    {
        $by = $this->user($request);

        [$done, $left] = $this->each($request, $model, Ability::ENTRIES_DELETE, fn (Entry $entry) => $this->entries->delete($model, $entry, $by->id)
            ? null
            : 'It is not in the trash');

        return $this->report($model, $done, $left, 'deleted for good');
    }

    /**
     * Runs $act on each ticked entry this account may do it to.
     *
     * @param  Closure(Entry): ?string  $act  Null when done, else why not.
     * @return array{int, array<string, int>} How many were done, and how many were left for each reason.
     */
    private function each(Request $request, SchemaModel $model, string $ability, Closure $act): array
    {
        // As many as one page of the list, so the work fits one request.
        $ids = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.EntryManager::PAGE_SIZE],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ])['ids'];

        $ids = array_values(array_map(intval(...), $ids));
        $found = $this->entries->getMany($model, $ids);
        $done = 0;
        $left = [];
        $waits = 0;

        foreach ($ids as $id) {
            $entry = $found[$id] ?? null;

            try {
                $why = match (true) {
                    $waits === self::MOST_WAITS => self::NOT_TRIED,
                    $entry === null => self::GONE,
                    ! $this->access->mayOnEntry($this->user($request), $ability, $this->entries->createdBy($entry), $model->id) => self::DENIED,
                    default => $act($entry),
                };
            } catch (LockTimeoutException) {
                $why = self::BUSY;
                $waits++;
            }

            if ($why === null) {
                $done++;
            } else {
                $left[$why] = ($left[$why] ?? 0) + 1;
            }
        }

        return [$done, $left];
    }

    /**
     * @param  array<string, int>  $left
     * @param  list<string>  $also  More to say about the ones that were done.
     */
    private function report(SchemaModel $model, int $done, array $left, string $verb, array $also = []): RedirectResponse
    {
        $count = fn (int $number) => $number === 1 ? '1 entry' : "{$number} entries";

        $message = [
            $done === 0 ? "No entry was {$verb}." : $count($done).' '.($done === 1 ? 'was' : 'were')." {$verb}.",
            ...$also,
        ];

        if ($left !== []) {
            $kept = array_sum($left);
            $message[] = $count($kept).' '.($kept === 1 ? 'was left as it is.' : 'were left as they are.');

            foreach ($left as $why => $number) {
                $message[] = "{$why} ({$count($number)}).";
            }
        }

        Inertia::flash('toast', [
            'type' => $left === [] ? 'success' : ($done === 0 ? 'error' : 'warning'),
            'message' => implode(' ', $message),
        ]);

        return back(fallback: route('admin.models.entries.index', $model));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
