<?php

namespace App\Http\Controllers\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\CheckedPublish;
use App\Entries\CheckedRestore;
use App\Entries\EntryCopy;
use App\Entries\EntryLinks;
use App\Entries\EntryManager;
use App\Http\Controllers\Controller;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublishRule;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use StarDust\Read\Entry;

/**
 * One action on the entries ticked in a list. Each entry is asked about as if
 * it were the only one: those that can't be done are left as they are, and the
 * answer says why. Publishing names each of those, the other actions count them.
 */
class EntryBulkController extends Controller
{
    private const DENIED = "Your role doesn't allow it for that entry";

    private const BUSY = 'Someone else was saving it';

    private const NOT_TRIED = 'It was not tried, because others were saving entries';

    private const GONE = 'It is no longer there';

    private const OUT_OF_TIME = 'It was not tried, because the request was running out of time';

    /** How many entries may keep the request waiting, since a host cuts a long one off. */
    private const MOST_WAITS = 2;

    /** After this long no further entry is started. Shared hosts often stop a request at 30 seconds. */
    private const SECONDS = 20;

    public function __construct(
        private readonly EntryManager $entries,
        private readonly SiteAccess $access,
        private readonly CheckedRestore $restores,
        private readonly CheckedPublish $publishes,
        private readonly PublishRule $publishing,
    ) {}

    public function trash(Request $request, SchemaModel $model): RedirectResponse
    {
        $by = $this->user($request);

        [$done, $left] = $this->each($model, $by, $this->ids($request), Ability::ENTRIES_TRASH, function (Entry $entry) use ($model, $by) {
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

        [$done, $left] = $this->each($model, $by, $this->ids($request), Ability::ENTRIES_RESTORE, function (Entry $entry) use ($model, $by, &$drafts, &$emptied) {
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

        [$done, $left] = $this->each($model, $by, $this->ids($request), Ability::ENTRIES_DELETE, fn (Entry $entry) => $this->entries->delete($model, $entry, $by->id)
            ? null
            : 'It is not in the trash');

        return $this->report($model, $done, $left, 'deleted for good');
    }

    public function publish(Request $request, SchemaModel $model): RedirectResponse
    {
        return $this->setPublished($request, $model, true);
    }

    public function unpublish(Request $request, SchemaModel $model): RedirectResponse
    {
        return $this->setPublished($request, $model, false);
    }

    /**
     * The entries come with the versions the list showed, so one that was
     * changed since isn't put online or taken offline unseen.
     */
    private function setPublished(Request $request, SchemaModel $model, bool $published): RedirectResponse
    {
        $sent = $request->validate([
            'entries' => ['required', 'array', 'min:1', 'max:'.EntryManager::PAGE_SIZE],
            'entries.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'entries.*.version' => ['required', 'integer', 'min:1'],
        ])['entries'];
        $box = $this->publishing->boxKey($model);

        if ($box === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'This model has no box that publishes its entries, so nothing was changed.']);

            return back(fallback: route('admin.models.entries.index', $model));
        }

        $by = $this->user($request);
        $versions = [];

        foreach ($sent as $row) {
            $versions[(int) $row['id']] = (int) $row['version'];
        }

        [$done, $left, $found] = $this->each($model, $by, array_keys($versions), Ability::ENTRIES_UPDATE,
            fn (Entry $entry) => $this->publishes->set($model, $entry->id, $box, $published, $versions[$entry->id], $by));

        $verb = $published ? 'published' : 'taken offline';
        $message = $done === 0 ? "No entry was {$verb}." : $this->count($done).' '.($done === 1 ? 'was' : 'were')." {$verb}.";

        if ($left !== []) {
            $kept = $this->count(count($left)).' '.(count($left) === 1 ? 'was' : 'were');
            $message .= " {$kept} left as ".(count($left) === 1 ? 'it is' : 'they are').', and the list says why.';

            $title = EntryCopy::title($model)?->key;
            $named = [];

            foreach ($left as $id => $why) {
                $entry = $found[$id] ?? null;
                $named[] = [
                    'id' => $id,
                    'name' => $entry === null ? "Entry {$id}" : EntryLinks::text($entry, $title),
                    'reason' => rtrim($why, '.').'.',
                    'url' => $entry === null || $this->entries->isTrashed($entry)
                        ? null
                        : route('admin.models.entries.edit', ['model' => $model->id, 'entry' => $id], false),
                ];
            }

            Inertia::flash('left', ['title' => "{$kept} not {$verb}", 'entries' => $named]);
        }

        Inertia::flash('toast', ['type' => $this->tone($done, $left), 'message' => $message]);

        return back(fallback: route('admin.models.entries.index', $model));
    }

    /**
     * @return list<int>
     */
    private function ids(Request $request): array
    {
        // As many as one page of the list, so the work fits one request.
        $ids = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.EntryManager::PAGE_SIZE],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ])['ids'];

        return array_values(array_map(intval(...), $ids));
    }

    /**
     * Runs $act on each ticked entry this account may do it to.
     *
     * @param  list<int>  $ids
     * @param  Closure(Entry): ?string  $act  Null when done, else why not.
     * @return array{int, array<int, string>, array<int, Entry>} How many were done, why each other one was left, by id, and the entries as they were.
     */
    private function each(SchemaModel $model, User $by, array $ids, string $ability, Closure $act): array
    {
        $found = $this->entries->getMany($model, $ids);
        $started = CarbonImmutable::now();
        $done = 0;
        $left = [];
        $waits = 0;

        foreach ($ids as $id) {
            $entry = $found[$id] ?? null;

            try {
                $why = match (true) {
                    $waits === self::MOST_WAITS => self::NOT_TRIED,
                    $started->diffInSeconds(CarbonImmutable::now()) >= self::SECONDS => self::OUT_OF_TIME,
                    $entry === null => self::GONE,
                    ! $this->access->mayOnEntry($by, $ability, $this->entries->createdBy($entry), $model->id) => self::DENIED,
                    default => $act($entry),
                };
            } catch (LockTimeoutException) {
                $why = self::BUSY;
                $waits++;
            }

            if ($why === null) {
                $done++;
            } else {
                $left[$id] = $why;
            }
        }

        return [$done, $left, $found];
    }

    /**
     * @param  array<int, string>  $left  Why each entry was left, by id.
     * @param  list<string>  $also  More to say about the ones that were done.
     */
    private function report(SchemaModel $model, int $done, array $left, string $verb, array $also = []): RedirectResponse
    {
        $message = [
            $done === 0 ? "No entry was {$verb}." : $this->count($done).' '.($done === 1 ? 'was' : 'were')." {$verb}.",
            ...$also,
        ];

        if ($left !== []) {
            $kept = count($left);
            $message[] = $this->count($kept).' '.($kept === 1 ? 'was left as it is.' : 'were left as they are.');

            foreach (array_count_values($left) as $why => $number) {
                $message[] = "{$why} ({$this->count($number)}).";
            }
        }

        Inertia::flash('toast', [
            'type' => $this->tone($done, $left),
            'message' => implode(' ', $message),
        ]);

        return back(fallback: route('admin.models.entries.index', $model));
    }

    private function count(int $number): string
    {
        return $number === 1 ? '1 entry' : "{$number} entries";
    }

    /**
     * @param  array<int, string>  $left
     */
    private function tone(int $done, array $left): string
    {
        return $left === [] ? 'success' : ($done === 0 ? 'error' : 'warning');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
