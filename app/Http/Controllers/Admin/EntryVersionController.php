<?php

namespace App\Http\Controllers\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Blocks\FieldFiles;
use App\Entries\CheckedWrites;
use App\Entries\EntryChangedException;
use App\Entries\EntryLinks;
use App\Entries\EntryManager;
use App\Entries\EntryVersions;
use App\Entries\VersionLimits;
use App\Entries\VersionRestorer;
use App\Files\File;
use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\EntryVersion;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublishRule;
use App\Schema\SchemaManager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use StarDust\Read\Entry;

/**
 * The History panel of the entry page: the versions of an entry, what one of
 * them held, and going back to it. An entry in the trash has no history to
 * open, as it has no page either.
 */
class EntryVersionController extends Controller
{
    private const PAGE_SIZE = 30;

    public function __construct(
        private readonly EntryManager $entries,
        private readonly EntryVersions $versions,
        private readonly VersionRestorer $restorer,
        private readonly VersionLimits $limits,
        private readonly EntryLinks $links,
        private readonly SiteAccess $access,
        private readonly PublishRule $publishing,
        private readonly SchemaManager $schema,
        private readonly CheckedWrites $writes,
    ) {}

    /**
     * The versions, newest first, starting with the entry as it is now.
     * `before` asks for the page of versions older than that one.
     */
    public function index(Request $request, SchemaModel $model, int $entry): JsonResponse
    {
        $before = $request->validate(['before' => ['nullable', 'integer', 'min:1']])['before'] ?? null;
        $current = $this->activeOr404($model, $entry);
        $rows = $this->versions->newest($model, $entry, self::PAGE_SIZE + 1, $before === null ? null : (int) $before);

        $list = $rows->take(self::PAGE_SIZE)->map(fn (EntryVersion $row) => $this->describe($row->version, $row->user_id, $row->key_id, $row->saved_at));

        if ($before === null) {
            $list->prepend($this->describeCurrent($current));
        }

        $names = User::query()->whereIn('id', $list->pluck('user_id')->filter()->unique())->pluck('name', 'id')->all();

        // A revoked key keeps its row, so what it wrote still has a name.
        $keys = ApiKey::query()->whereIn('id', $list->pluck('key_id')->filter()->unique())->pluck('name', 'id')->all();

        // What a version changed is kept with the one before it.
        $changes = $rows->keyBy('version');

        return response()->json([
            'data' => $list->map(fn (array $item) => [
                'version' => $item['version'],
                'saved_at' => $item['saved_at']?->format(DATE_ATOM),
                'saved_by' => $this->author($item, $names, $keys),
                'changed' => array_values($changes->get($item['version'] - 1)->changed_fields ?? []),
                'latest' => $item['version'] === $this->entries->version($current),
            ])->values(),
            'next' => $rows->count() > self::PAGE_SIZE ? $list->last()['version'] : null,
            // How many older versions this account may delete, all at once.
            'deletable' => $this->mayForget($this->user($request), $model, $current) ? $this->versions->count($model, $entry) : 0,
            'limits' => ['days' => $this->limits->days(), 'count' => $this->limits->count()],
        ]);
    }

    /**
     * What one version held, what the one before it held and what the entry
     * holds now, all by field key, with the names of the files and entries
     * they point at.
     */
    public function show(Request $request, SchemaModel $model, int $entry, int $version): JsonResponse
    {
        $user = $this->user($request);
        $current = $this->activeOr404($model, $entry);
        $latest = $this->entries->version($current);
        $row = $version === $latest ? null : ($this->versions->find($model, $entry, $version) ?? abort(404));
        $previous = $this->versions->find($model, $entry, $version - 1);

        $now = Arr::only($current->fields, $model->fields->pluck('key')->all());
        $held = $row === null ? $now : $this->valuesOf($model, $row);
        $before = $previous === null ? null : $this->valuesOf($model, $previous);

        $removed = $row === null ? [] : array_diff_key($row->fields, $model->fields->keyBy('id')->all());
        $removed = array_filter($removed, fn (array $field) => ! in_array($field['value'] ?? null, [null, '', []], true));

        $mayEdit = $row !== null
            && $this->access->mayOnEntry($user, Ability::ENTRIES_UPDATE, $this->entries->createdBy($current), $model->id);
        $refused = $mayEdit ? $this->refusal($model, $current, $user) : null;
        $mayRestore = $mayEdit && $refused === null;

        $named = array_map(
            fn (array $values) => new Entry($current->id, $current->tenantId, $current->modelId, $values, $current->createdAt, null),
            array_values(array_filter([$held, $before, $now], is_array(...))),
        );

        return response()->json([
            'version' => $version,
            'values' => (object) $held,
            'before' => $before === null ? null : (object) $before,
            'now' => (object) $now,
            'latest' => $latest,
            'removed' => array_values($removed),
            'files' => (object) $this->fileNames($model, $named, $removed),
            'links' => (object) array_map(
                fn (array $names) => (object) $names,
                $this->links->labels($model->fields->where('type', 'relation'), $named, $user, null),
            ),
            'may_restore' => $mayRestore,
            // Why not, when it is published and this account may not publish.
            'refused' => $refused,
            'kept' => (object) ($mayRestore ? $this->restorer->plan($model, $current, $row, $user)['kept'] : []),
        ]);
    }

    /**
     * Saves the values of an older version as a new one, so nothing is lost.
     * `current` is the version the person compared it with.
     */
    public function restore(Request $request, SchemaModel $model, int $entry, int $version): RedirectResponse
    {
        $input = $request->validate(['current' => ['required', 'integer', 'min:1']]);
        $current = $this->activeOr404($model, $entry);
        abort_unless($this->access->mayOnEntry($this->user($request), Ability::ENTRIES_UPDATE, $this->entries->createdBy($current), $model->id), 403);

        $row = $this->versions->find($model, $entry, $version) ?? abort(404);

        if ($this->schema->outOfStep($model)) {
            return $this->back($model, $entry, 'error', "The last change to this model didn't finish, so nothing was restored. Open the model builder and finish it, then try again.");
        }

        try {
            return $this->writes->run($model, fn () => $this->putBack($model, $entry, $row, $this->user($request), (int) $input['current']));
        } catch (LockTimeoutException) {
            return $this->back($model, $entry, 'error', 'Someone else is saving this entry. Try again in a moment.');
        } catch (EntryChangedException) {
            return $this->back($model, $entry, 'error', 'Somebody saved this entry in the meantime, so nothing was restored. Open its history again.');
        }
    }

    /**
     * Run as one save of the model, so what the checks find free is still
     * free when it is written.
     *
     * @throws EntryChangedException when the entry has moved on from $basedOn
     * @throws LockTimeoutException
     */
    private function putBack(SchemaModel $model, int $entry, EntryVersion $row, User $user, int $basedOn): RedirectResponse
    {
        // Read again, so the checks see what the last holder wrote.
        $current = $this->activeOr404($model, $entry);
        $refused = $this->refusal($model, $current, $user);

        if ($refused !== null) {
            return $this->back($model, $entry, 'error', "Nothing was restored. {$refused}");
        }

        $plan = $this->restorer->plan($model, $current, $row, $user);

        if ($plan['refusal'] !== null) {
            return $this->back($model, $entry, 'error', "Can't restore it. {$plan['refusal']}");
        }

        if ($this->entries->update($model, $entry, $plan['fields'], $user->id, $basedOn) === $basedOn) {
            return $this->back($model, $entry, 'info', "There was nothing to restore from version {$row->version}.");
        }

        $kept = $model->fields->whereIn('key', array_keys($plan['kept']))->pluck('label')->all();

        return $this->back($model, $entry, 'success', "Version {$row->version} restored.".($kept === [] ? '' : ' Not changed: '.implode(', ', $kept).'.'));
    }

    /**
     * Removes every kept version of one entry, for when an old one holds
     * something that must not be kept, such as someone's phone number.
     * Whoever may delete the entry for good may do it.
     */
    public function destroy(Request $request, SchemaModel $model, int $entry, ActivityLog $activity): RedirectResponse
    {
        $current = $this->activeOr404($model, $entry);
        abort_unless($this->mayForget($this->user($request), $model, $current), 403);

        try {
            $removed = $this->entries->forgetVersions($entry);
        } catch (LockTimeoutException) {
            return $this->back($model, $entry, 'error', 'Someone else is saving this entry. Try again in a moment.');
        }

        if ($removed > 0) {
            // No value of the entry goes into the log.
            $activity->record(ActivityAction::ENTRY_HISTORY_DELETED, $model, ['entry' => $entry, 'versions' => $removed]);
        }

        return $this->back($model, $entry, 'success', "This entry's history is deleted.");
    }

    /**
     * How long this site keeps old versions, for every entry on it.
     */
    public function limits(Request $request, ActivityLog $activity): RedirectResponse
    {
        $input = $request->validate([
            'days' => ['required', 'integer', 'min:0', 'max:'.VersionLimits::MOST_DAYS],
            'count' => ['required', 'integer', 'min:1', 'max:'.VersionLimits::MOST_COUNT],
        ]);

        [$days, $count] = [(int) $input['days'], (int) $input['count']];

        if ([$days, $count] !== [$this->limits->days(), $this->limits->count()]) {
            $this->limits->save($days, $count);
            $activity->record(ActivityAction::HISTORY_UPDATED, null, ['days' => $days, 'count' => $count]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'History settings saved.']);

        return back();
    }

    /**
     * Why publishing keeps this account from changing the entry, if it does.
     * A restore leaves the published box alone, so the entry as it is now
     * decides.
     */
    private function refusal(SchemaModel $model, Entry $current, User $user): ?string
    {
        return $this->publishing->problems($model, $current->fields, $current, $user)[''][0] ?? null;
    }

    private function mayForget(User $user, SchemaModel $model, Entry $current): bool
    {
        return $this->access->mayOnEntry($user, Ability::ENTRIES_DELETE, $this->entries->createdBy($current), $model->id);
    }

    private function back(SchemaModel $model, int $entry, string $type, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        return to_route('admin.models.entries.edit', ['model' => $model, 'entry' => $entry]);
    }

    /**
     * What a version held, by the keys the model's fields have now. A field
     * it didn't know is left out.
     *
     * @return array<string, mixed>
     */
    private function valuesOf(SchemaModel $model, EntryVersion $row): array
    {
        return $model->fields
            ->filter(fn (SchemaField $field) => $row->held($field)['known'])
            ->mapWithKeys(fn (SchemaField $field) => [$field->key => $row->held($field)['value']])
            ->all();
    }

    /**
     * @return array{version: int, user_id: int|null, key_id: int|null, saved_at: CarbonImmutable|null}
     */
    private function describe(int $version, ?int $userId, ?int $keyId, ?CarbonImmutable $savedAt): array
    {
        return ['version' => $version, 'user_id' => $userId, 'key_id' => $keyId, 'saved_at' => $savedAt];
    }

    /**
     * @return array{version: int, user_id: int|null, key_id: int|null, saved_at: CarbonImmutable|null}
     */
    private function describeCurrent(Entry $entry): array
    {
        return $this->describe($this->entries->version($entry), $this->entries->updatedBy($entry), $this->entries->updatedByKey($entry), $this->entries->savedAt($entry));
    }

    /**
     * Who saved a version, for the page to word. Nobody means StarSystem did
     * it by itself, except on a version from before that was kept.
     *
     * @param  array{version: int, user_id: int|null, key_id: int|null, saved_at: CarbonImmutable|null}  $item
     * @param  array<int, string>  $names
     * @param  array<int, string>  $keys  The names of API keys by id.
     * @return array{kind: 'person'|'former'|'key'|'system'|'unknown', name: string|null}
     */
    private function author(array $item, array $names, array $keys): array
    {
        return match (true) {
            $item['key_id'] !== null => ['kind' => 'key', 'name' => $keys[$item['key_id']] ?? null],
            $item['user_id'] !== null && isset($names[$item['user_id']]) => ['kind' => 'person', 'name' => $names[$item['user_id']]],
            $item['user_id'] !== null => ['kind' => 'former', 'name' => null],
            $item['saved_at'] === null => ['kind' => 'unknown', 'name' => null],
            default => ['kind' => 'system', 'name' => null],
        };
    }

    /**
     * The names of the files these values point at, by uuid. A file of
     * another site or one that is gone is missing.
     *
     * @param  list<Entry>  $entries
     * @param  array<string, array{label: string, type: string, value: mixed}>  $removed
     * @return array<string, string>
     */
    private function fileNames(SchemaModel $model, array $entries, array $removed): array
    {
        $uuids = collect($entries)
            ->flatMap(fn (Entry $entry) => $model->fields->flatMap(fn (SchemaField $field) => FieldFiles::ids($field, $entry->fields[$field->key] ?? null)))
            // A field that is gone can't be asked what it held, only its type.
            ->merge(array_merge([], ...array_values(array_map(
                fn (array $field) => FieldFiles::ids((new SchemaField)->forceFill(['type' => $field['type']]), $field['value']),
                $removed,
            ))))
            ->unique();

        /** @var array<string, string> */
        return $uuids->isEmpty() ? [] : File::query()->whereIn('uuid', $uuids)->pluck('original_name', 'uuid')->all();
    }

    private function activeOr404(SchemaModel $model, int $id): Entry
    {
        $entry = $this->entries->get($model, $id);

        return $entry === null || $this->entries->isTrashed($entry) ? abort(404) : $entry;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
