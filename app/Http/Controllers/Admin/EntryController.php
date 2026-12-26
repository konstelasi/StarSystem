<?php

namespace App\Http\Controllers\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Blocks\BlockList;
use App\Blocks\FieldFiles;
use App\Entries\AddressFill;
use App\Entries\CheckedRestore;
use App\Entries\CheckedWrites;
use App\Entries\EntryChangedException;
use App\Entries\EntryChecks;
use App\Entries\EntryCopy;
use App\Entries\EntryFiles;
use App\Entries\EntryFormProps;
use App\Entries\EntryLinks;
use App\Entries\EntryList;
use App\Entries\EntryManager;
use App\Entries\EntryProposals;
use App\Entries\RestoredEntry;
use App\Files\File;
use App\Http\Controllers\Controller;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\Preview\PreviewAddress;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublishRule;
use App\Schema\FieldSpec;
use App\Schema\FieldTypes\Core\RelationType;
use App\Schema\FieldTypes\FieldTypeRegistry;
use App\Schema\ModelSchema;
use App\Schema\SchemaManager;
use App\Settings\KeepingTimes;
use App\Slots\EntryFormSlot;
use App\Slots\EntryListSlot;
use App\Slots\Slot;
use App\Slots\SlotRenderer;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use StarDust\Exception\InvalidCursorException;
use StarDust\Read\Entry;

/**
 * The admin's entries: a model's actual content records.
 */
class EntryController extends Controller
{
    private const BUSY = 'Someone else is saving this entry. Try again in a moment.';

    public function __construct(
        private readonly EntryManager $entries,
        private readonly SchemaManager $schema,
        private readonly SiteAccess $access,
        private readonly EntryLinks $links,
        private readonly EntryChecks $checks,
        private readonly CheckedWrites $writes,
        private readonly PublishRule $publishing,
        private readonly CheckedRestore $restores,
        private readonly EntryFiles $files,
        private readonly FieldTypeRegistry $types,
        private readonly BlockList $blocks,
    ) {}

    public function index(Request $request, SchemaModel $model, EntryList $list): Response
    {
        return $this->listing($request, $model, $list, trashed: false);
    }

    public function trash(Request $request, SchemaModel $model, EntryList $list): Response
    {
        return $this->listing($request, $model, $list, trashed: true);
    }

    /**
     * One page of this model's active entries for a relation field's picker,
     * each named by the field `label` (a field id of this model). `q` narrows
     * them by the start of that name when `searchable` is true. A model being
     * deleted has nothing to pick from.
     */
    public function lookup(Request $request, SchemaModel $model): JsonResponse
    {
        abort_if($model->isDeleting(), 404);

        $input = $request->validate([
            'label' => ['required', 'string'],
            'q' => ['nullable', 'string', 'max:100'],
            'cursor' => ['nullable', 'string'],
        ]);

        $labelField = $model->fields->first(fn (SchemaField $field) => $field->id === $input['label']
            && RelationType::canLabel($field->type, $field->settings));

        if ($labelField === null) {
            throw ValidationException::withMessages(['label' => 'Choose a field of this model that can name its entries.']);
        }

        try {
            ['page' => $page, 'searchable' => $searchable] = $this->entries->lookup($model, $labelField, $input['q'] ?? null, $input['cursor'] ?? null);
        } catch (InvalidCursorException) {
            abort(404);
        }

        return response()->json([
            'data' => array_map(fn (Entry $entry) => [
                'id' => $entry->id,
                'label' => EntryLinks::text($entry, $labelField->key),
            ], $page->rows),
            'nextCursor' => $page->nextCursor?->opaque,
            'searchable' => $searchable,
        ]);
    }

    /**
     * The toast offers Undo, since the entry is only one click from coming
     * back.
     */
    public function moveToTrash(Request $request, SchemaModel $model, int $entry): RedirectResponse
    {
        $found = $this->entryOr404($model, $entry);
        $this->authorize($request, $model, Ability::ENTRIES_TRASH, $found);

        if (! $this->entries->isTrashed($found)) {
            try {
                $this->entries->trash($model, $found, $request->user()?->id);
            } catch (LockTimeoutException) {
                return $this->busy();
            }
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Moved to trash.',
            'action' => ['label' => 'Undo', 'url' => route('admin.models.entries.restore', ['model' => $model, 'entry' => $entry], absolute: false)],
        ]);

        // Back to the list as it was, with its filters.
        return back(fallback: route('admin.models.entries.index', $model));
    }

    /**
     * Back to wherever the restore came from: the trash, or the list when
     * it was the Undo of a move.
     */
    public function restore(Request $request, SchemaModel $model, int $entry): RedirectResponse
    {
        $found = $this->entryOr404($model, $entry);
        $this->authorize($request, $model, Ability::ENTRIES_RESTORE, $found);
        $restored = new RestoredEntry(false, []);

        if ($this->entries->isTrashed($found)) {
            try {
                $restored = $this->restores->restore($model, $entry, $this->user($request)) ?? abort(404);
            } catch (LockTimeoutException) {
                return $this->busy();
            }

            if (is_string($restored)) {
                Inertia::flash('toast', ['type' => 'error', 'message' => "Can't restore it. {$restored}"]);

                return back(fallback: route('admin.models.entries.trash', $model));
            }
        }

        Inertia::flash('toast', $this->restoredToast($restored));

        return back(fallback: route('admin.models.entries.trash', $model));
    }

    private function busy(): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => self::BUSY]);

        return back();
    }

    /**
     * @return array{type: string, message: string}
     */
    private function restoredToast(RestoredEntry $restored): array
    {
        $left = $restored->left;
        $labels = array_keys($left);
        $message = $restored->asDraft
            ? 'Entry restored as a draft, because you may not publish entries of this model.'
            : 'Entry restored.';

        $message .= match (count($left)) {
            0 => '',
            1 => " {$labels[0]} is empty now, because \"{$left[$labels[0]]}\" no longer fits that field.",
            default => ' These are empty now, because their old values no longer fit: '.implode(', ', $labels).'.',
        };

        return ['type' => $restored->asDraft ? 'warning' : ($left === [] ? 'success' : 'info'), 'message' => $message];
    }

    /**
     * Deletes a trashed entry for good, with StarDust's own delete, which
     * has no restore. An active entry has to go through the trash first.
     */
    public function destroy(Request $request, SchemaModel $model, int $entry): RedirectResponse
    {
        $found = $this->entryOr404($model, $entry);
        $this->authorize($request, $model, Ability::ENTRIES_DELETE, $found);

        if (! $this->entries->isTrashed($found)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Move it to the trash first.']);

            return to_route('admin.models.entries.index', $model);
        }

        try {
            if (! $this->entries->delete($model, $found, $request->user()?->id)) {
                Inertia::flash('toast', ['type' => 'error', 'message' => 'Move it to the trash first.']);

                return to_route('admin.models.entries.index', $model);
            }
        } catch (LockTimeoutException) {
            return $this->busy();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Entry deleted for good.']);

        return back(fallback: route('admin.models.entries.trash', $model));
    }

    /**
     * One page at a time. "Load more" asks for the next page with `cursor`
     * and the client appends it, since `entries` is a merge prop.
     */
    private function listing(Request $request, SchemaModel $model, EntryList $list, bool $trashed): Response
    {
        $columns = $this->listColumns($model);
        // A page of blocks is too much to send for a cell, so its words are
        // made here and the value stays.
        $sent = $columns->reject(fn (SchemaField $field) => $field->type === 'blocks');
        $keys = $sent->pluck('key')->all();

        $cursor = $request->query('cursor');

        // "Only mine" asks for the entries the signed-in account made.
        $mine = $request->boolean('mine');
        $query = $list->read($model, $request->query(), $this->links->hiddenKeys($model, $this->user($request)));

        // With the version, which a list leaves out unless asked and publishing
        // several sends back.
        $select = [...$model->fields->map(fn (SchemaField $field) => $field->key)->values()->all(), EntryManager::VERSION_FIELD];

        try {
            $page = $this->entries->page($model, is_string($cursor) ? $cursor : null, $trashed, $mine ? $request->user()?->id : null, $query->match, sort: $query->order, select: $select);
        } catch (InvalidCursorException) {
            abort(404);
        }

        // Full field specs, so the list can show each value by its type.
        $specs = collect(ModelSchema::fromModel($model)->fields)->keyBy(fn (FieldSpec $spec) => $spec->key);
        $fileNames = $this->fileNames($sent, $page->rows);
        $authors = $this->authorNames($page->rows);

        // Only the list's own relation columns are named, and only the first
        // few links of each cell.
        $relations = $columns->where('type', 'relation');
        $links = $this->links->labels($relations, $page->rows, $this->user($request));
        // Nothing in the trash is online, whatever its box says.
        $states = $trashed ? [] : $this->publishing->states($model, $page->rows);

        return Inertia::render('admin/entries/Index', [
            'model' => ['id' => $model->id, 'label' => $model->label],
            'view' => $trashed ? 'trash' : 'active',
            'hasFields' => $model->fields->isNotEmpty(),
            'columns' => $columns->map(fn (SchemaField $field) => $specs[$field->key]->toJson())->values(),
            'entries' => Inertia::merge(collect($page->rows)->map(fn (Entry $entry) => [
                'id' => $entry->id,
                'version' => $this->entries->version($entry),
                'values' => Arr::only($entry->fields, $keys),
                // Per row rather than per page, so "Load more" brings the
                // names of the files it appends.
                'file_names' => (object) Arr::only($fileNames, $this->fileUuids($sent, $entry)),
                // By field, since two fields can name one entry differently.
                // What only PHP words: a module's type and a page of blocks.
                'texts' => (object) $columns->mapWithKeys(fn (SchemaField $field) => [
                    $field->key => $field->type === 'blocks'
                        ? $this->blocks->summary($entry->fields[$field->key] ?? null)
                        : $this->types->moduleText($field->type, $entry->fields[$field->key] ?? null, $field->settings),
                ])->filter(fn (?string $text) => $text !== null)->all(),
                'links' => (object) $relations->mapWithKeys(fn (SchemaField $field) => [
                    $field->key => (object) Arr::only($links[$field->key] ?? [], EntryLinks::idsIn($field, $entry, EntryLinks::PER_CELL)),
                ])->all(),
                'created_at' => $entry->createdAt->format(DATE_ATOM),
                'trashed_at' => $this->entries->trashedAt($entry)?->format(DATE_ATOM),
                'author' => $this->author($this->entries->createdBy($entry), $authors),
                // What this account may do to this entry, which depends on who
                // made it. The server asks again when the action arrives.
                'can' => $this->can($request, $model, $entry),
                'state' => $states[$entry->id] ?? null,
            ])->values()),
            'mine' => $mine,
            'sort' => $query->sort,
            'sortable' => $query->sortable,
            'filters' => [
                'fields' => $query->fields,
                'values' => (object) $query->values,
                'state' => $query->state,
                'hasState' => $query->publishedKey !== null,
                'stateWaits' => $query->stateWaits,
            ],
            'nextCursor' => $page->nextCursor?->opaque,
            'trashDays' => app(KeepingTimes::class)->entryTrashDays(),
            'hookSlots' => fn () => ['entry_list' => $trashed ? [] : $this->parts(new EntryListSlot($model), $request)],
        ]);
    }

    /**
     * With `copy`, the form of a new entry starts with that entry's values.
     */
    public function create(Request $request, SchemaModel $model, EntryFormProps $form): Response
    {
        // A refused save comes back to the same address, so the form stays up
        // when the original has been deleted for good meanwhile.
        $original = $this->original($request, $model, $request->query('copy'), mayBeGone: $request->session()->has('errors'));

        // As on the edit page, a refused save comes back here and keeps the form.
        abort_if($original !== null && $this->entries->isTrashed($original) && ! $request->session()->has('errors'), 404);

        return Inertia::render('admin/entries/Create', [
            'copy' => $original === null ? null : $this->copyProps($request, $model, $original),
            'model' => ['id' => $model->id, 'label' => $model->label],
            'schema' => $this->schema->export($model),
            'publishLocked' => $this->publishing->lockedKey($model, $this->user($request)),
            // Why nothing can be created here, on a model where all is public.
            'refused' => $this->publishing->problems($model, [], null, $this->user($request))[''][0] ?? null,
            ...$form->for($model),
            'hookSlots' => fn () => ['entry_form' => $this->parts(new EntryFormSlot($model, null), $request)],
        ]);
    }

    public function store(Request $request, SchemaModel $model): RedirectResponse
    {
        try {
            $entry = $this->writes->run($model, function () use ($request, $model) {
                // An original deleted for good holds nothing, so the form is saved as any new entry.
                $original = $this->original($request, $model, $request->input('copy_of'), mayBeGone: true);

                if ($original !== null && $this->entries->isTrashed($original)) {
                    throw ValidationException::withMessages(['form' => 'Somebody moved the entry you copied to the trash, so nothing was saved. Restore it from the trash in another tab, then save again here.']);
                }

                $held = $original === null ? null : EntryCopy::held($model, $original, $request->input('block_ids'));

                return $this->entries->create($model, $this->validated($request, $model, original: $held), $request->user()?->id);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['form' => 'Someone else is saving entries of this model. Try again in a moment.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Entry created.']);

        return to_route('admin.models.entries.edit', ['model' => $model, 'entry' => $entry]);
    }

    /**
     * Values are sent as stored, keyed by the model's field keys only; the
     * form turns them into what each input expects (see formValue() in
     * resources/js/fields).
     */
    public function edit(Request $request, SchemaModel $model, int $entry, EntryFormProps $form, EntryProposals $proposals, PreviewAddress $preview): Response|RedirectResponse
    {
        $found = $this->entryOr404($model, $entry);

        // A save that was refused comes back here, and the page stays up so the
        // form keeps what was typed.
        if ($this->entries->isTrashed($found) && ! $request->session()->has('errors')) {
            return $this->restoreFirst($model);
        }

        $savedBy = $this->entries->updatedBy($found);
        $names = $this->userNames([$this->entries->createdBy($found), $savedBy]);
        $mayEdit = $this->access->mayOnEntry($this->user($request), Ability::ENTRIES_UPDATE, $this->entries->createdBy($found), $model->id);
        $refused = $mayEdit ? $this->publishing->problems($model, $found->fields, $found, $this->user($request))[''][0] ?? null : null;

        // The files and linked entries a suggested change points at are named too.
        $waiting = $proposals->forPage($model, $found, $this->user($request));
        $named = [$found];

        foreach ($waiting as $proposal) {
            foreach ([$proposal['before'], $proposal['after']] as $values) {
                $named[] = new Entry($found->id, $found->tenantId, $found->modelId, $values, $found->createdAt, null);
            }
        }

        return Inertia::render('admin/entries/Edit', [
            'model' => ['id' => $model->id, 'label' => $model->label],
            'schema' => $this->schema->export($model),
            ...$form->for($model),
            // The host of the outside website, where it can show this entry.
            'previewOn' => $preview->hostFor($model),
            'hookSlots' => fn () => ['entry_form' => $this->parts(new EntryFormSlot($model, $found->id), $request)],
            'entry' => [
                'id' => $found->id,
                // Sent back with the save, so one made from an older version
                // is refused instead of undoing somebody else's.
                'version' => $this->entries->version($found),
                'created_at' => $found->createdAt->format(DATE_ATOM),
                'author' => $this->author($this->entries->createdBy($found), $names),
                'saved_at' => $this->entries->savedAt($found)?->format(DATE_ATOM),
                'saved_by' => $savedBy === null ? null : ($names[$savedBy] ?? null),
                // Whether this account may save changes to this entry.
                'can_update' => $mayEdit && $refused === null,
                // Why not, when it is published and this account may not publish.
                'refused' => $refused,
                'published' => $this->publishing->isPublished($model, $found),
                'state' => $this->publishing->state($model, $found),
            ],
            // The published box, when this account may not change it.
            'publishLocked' => $this->publishing->lockedKey($model, $this->user($request)),
            'values' => (object) Arr::only($found->fields, $model->fields->pluck('key')->all()),
            'proposals' => $waiting,
            'files' => (object) $this->fileNames($model->fields, $named),
            'links' => $this->linkNames($request, $model, $named),
        ]);
    }

    /**
     * The entry a new one is copied from, or null when it isn't a copy.
     * Copying takes seeing the original. With $mayBeGone, one that isn't there
     * any more gives null too, and otherwise it is a missing page.
     */
    private function original(Request $request, SchemaModel $model, mixed $id, bool $mayBeGone = false): ?Entry
    {
        if ($id === null) {
            return null;
        }

        abort_unless($this->access->allows($this->user($request), Ability::ENTRIES_VIEW, $model->id), 403);
        abort_unless(is_int($id) || (is_string($id) && ctype_digit($id)), 404);

        return $mayBeGone ? $this->entries->get($model, (int) $id) : $this->entryOr404($model, (int) $id);
    }

    /**
     * @return array<string, mixed>
     */
    private function copyProps(Request $request, SchemaModel $model, Entry $original): array
    {
        $public = app(PublicAccess::class)->forModel($model);
        $box = $public?->publishedField === null ? null : $model->fields->firstWhere('id', $public->publishedField)?->key;

        return [
            'of' => $original->id,
            'name' => EntryLinks::text($original, EntryCopy::title($model)?->key),
            'values' => (object) EntryCopy::values($model, $original->fields, $box),
            // With no published box, saving the copy puts it online.
            'publicAtOnce' => $public !== null && $public->publishedField === null,
            'files' => (object) $this->fileNames($model->fields, [$original]),
            'links' => $this->linkNames($request, $model, [$original]),
        ];
    }

    /**
     * Every linked entry of a form, not just the first few of a cell.
     *
     * @param  list<Entry>  $rows
     */
    private function linkNames(Request $request, SchemaModel $model, array $rows): object
    {
        return (object) array_map(
            fn (array $names) => (object) $names,
            $this->links->labels($model->fields->where('type', 'relation'), $rows, $this->user($request), null),
        );
    }

    public function update(Request $request, SchemaModel $model, int $entry): RedirectResponse
    {
        $found = $this->entryOr404($model, $entry);
        $this->authorize($request, $model, Ability::ENTRIES_UPDATE, $found);

        $this->refuseTrashedSave($found);

        $basedOn = $request->validate(['version' => ['nullable', 'integer', 'min:1']])['version'] ?? null;

        try {
            $this->writes->run($model, function () use ($request, $model, $entry, $basedOn) {
                // Read again, so the checks see what the last holder wrote.
                $current = $this->entryOr404($model, $entry);
                $this->refuseTrashedSave($current);

                $this->entries->update($model, $entry, $this->validated($request, $model, $current), $request->user()?->id, $basedOn === null ? null : (int) $basedOn);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['form' => self::BUSY]);
        } catch (EntryChangedException) {
            // The page that comes back holds the entry as it is now, and the
            // form still holds what was typed, so it can show both.
            throw ValidationException::withMessages(['version' => 'Somebody else saved this entry while you were editing it, so your changes are not saved yet.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Entry saved.']);

        return to_route('admin.models.entries.edit', ['model' => $model, 'entry' => $entry]);
    }

    /**
     * A trashed entry is restored before it can be edited, so an edit never
     * lands on something about to be purged.
     */
    private function restoreFirst(SchemaModel $model): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'info', 'message' => 'Restore this entry to edit it.']);

        return to_route('admin.models.entries.trash', $model);
    }

    /**
     * An error on the form, since a redirect to the trash would throw away
     * what the person typed.
     */
    private function refuseTrashedSave(Entry $entry): void
    {
        if ($this->entries->isTrashed($entry)) {
            throw ValidationException::withMessages(['form' => 'Somebody moved this entry to the trash while you were editing it, so nothing was saved. Restore it from the trash in another tab, then save again here.']);
        }
    }

    /**
     * Refuses the action unless this account may do it to this entry: it
     * holds the ability for every entry of this model, or its own form for
     * one it made.
     */
    private function authorize(Request $request, SchemaModel $model, string $ability, Entry $entry): void
    {
        abort_unless($this->access->mayOnEntry($this->user($request), $ability, $this->entries->createdBy($entry), $model->id), 403);
    }

    /**
     * @return array{update: bool, trash: bool, restore: bool, delete: bool}
     */
    private function can(Request $request, SchemaModel $model, Entry $entry): array
    {
        $user = $this->user($request);
        $author = $this->entries->createdBy($entry);

        return [
            'update' => $this->access->mayOnEntry($user, Ability::ENTRIES_UPDATE, $author, $model->id),
            'trash' => $this->access->mayOnEntry($user, Ability::ENTRIES_TRASH, $author, $model->id),
            'restore' => $this->access->mayOnEntry($user, Ability::ENTRIES_RESTORE, $author, $model->id),
            'delete' => $this->access->mayOnEntry($user, Ability::ENTRIES_DELETE, $author, $model->id),
        ];
    }

    /**
     * The names of the accounts that made these entries, by user id. An
     * account that has since been deleted is missing.
     *
     * @param  list<Entry>  $entries
     * @return array<int, string>
     */
    private function authorNames(array $entries): array
    {
        return $this->userNames(array_map(fn (Entry $entry) => $this->entries->createdBy($entry), $entries));
    }

    /**
     * The names of these accounts by user id, ignoring ids that are null.
     *
     * @param  list<int|null>  $ids
     * @return array<int, string>
     */
    private function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        if ($ids === []) {
            return [];
        }

        /** @var array<int, string> */
        return User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /**
     * Who made an entry, for the page to word: a name; a former member,
     * whose account is gone; or unknown, for an entry written before
     * authors were kept.
     *
     * @param  array<int, string>  $names
     * @return array{state: 'known'|'former'|'unknown', name: string|null}
     */
    private function author(?int $id, array $names): array
    {
        if ($id === null) {
            return ['state' => 'unknown', 'name' => null];
        }

        return isset($names[$id])
            ? ['state' => 'known', 'name' => $names[$id]]
            : ['state' => 'former', 'name' => null];
    }

    /**
     * @return list<array{component: string, props: array<string, mixed>, src: string}>
     */
    private function parts(Slot $slot, Request $request): array
    {
        return app(SlotRenderer::class)->render($slot, $this->user($request));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /**
     * EntryManager::get() is already null for another model's, another
     * site's or a deleted entry.
     */
    private function entryOr404(SchemaModel $model, int $id): Entry
    {
        return $this->entries->get($model, $id) ?? abort(404);
    }

    /**
     * The values to save, checked. $stored is the entry being edited, which
     * an update replaces whole.
     *
     * A link to a model this account can't view is left as it is: whatever
     * the request says about it is ignored and the stored value stays. A
     * required one can't be filled in, so a new entry is refused.
     *
     * An update also keeps the value of a field the form didn't send, such as
     * one added after the page was opened, and of a field whose type isn't
     * installed. A value posted under a key the model doesn't have refuses the
     * save, since the field was renamed or removed under the person.
     *
     * A copy is a new entry, but what its original holds counts as held, and
     * its original gives the values the form can't send.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, SchemaModel $model, ?Entry $stored = null, ?Entry $original = null): array
    {
        if ($this->schema->outOfStep($model)) {
            throw ValidationException::withMessages(['form' => "The last change to this model didn't finish, so entries can't be saved yet. Open the model builder and finish it, then save again."]);
        }

        $held = $stored ?? $original;
        $hidden = $this->links->hiddenKeys($model, $this->user($request));
        $input = $request->all();
        $posted = is_array($input['fields'] ?? null) ? $input['fields'] : [];

        if (array_diff(array_keys($posted), $model->fields->pluck('key')->all()) !== []) {
            throw ValidationException::withMessages(['form' => 'The fields of this model changed after you opened this page. Copy anything you need, then reload the page.']);
        }

        // The fields whose input is ignored and whose stored value stays.
        $kept = $hidden;
        foreach ($model->fields as $field) {
            if ($this->types->find($field->type) === null || ($stored !== null && ! array_key_exists($field->key, $posted))) {
                $kept[] = $field->key;
            }
        }

        $rules = [];
        foreach ($this->entries->rulesFor($model, $held->fields ?? []) as $key => $fieldRules) {
            if (! in_array(explode('.', $key)[0], $kept, true)) {
                $rules["fields.{$key}"] = $fieldRules;
            }
        }

        foreach ($kept as $key) {
            Arr::forget($input, "fields.{$key}");
        }

        if ($stored === null && is_array($input['fields'] ?? null)) {
            $input['fields'] = AddressFill::fill($model, $input['fields']);
        }

        $validated = Validator::make($input, $rules)->validate();
        $fields = $this->entries->normalizeFields($model, $validated['fields'] ?? []);

        foreach ($model->fields->where('type', 'blocks')->whereNotIn('key', $kept) as $field) {
            if (array_key_exists($field->key, $fields)) {
                $fields[$field->key] = $this->blocks->carry($fields[$field->key], $held?->fields[$field->key] ?? null);
            }
        }

        if ($stored === null) {
            $this->refuseRequiredHidden($model, array_values(array_filter($hidden, fn (string $key) => ($held->fields[$key] ?? null) === null)));
        }

        foreach ($kept as $key) {
            if (($held->fields[$key] ?? null) !== null) {
                $fields[$key] = $held->fields[$key];
            }
        }

        $errors = array_merge_recursive(
            $this->files->check($model, $fields, $held),
            $this->links->check($model, $fields, $held),
            EntryChecks::formErrors($this->checks->problems($model, $fields, $stored, $this->user($request))),
        );

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $fields;
    }

    /**
     * A new entry can't fill in a required link its author can't see the
     * entries of. An existing one that is already empty stays empty.
     *
     * @param  list<string>  $hidden
     */
    private function refuseRequiredHidden(SchemaModel $model, array $hidden): void
    {
        $messages = [];

        foreach ($model->fields->whereIn('key', $hidden)->where('required', true) as $field) {
            $target = RelationType::target($field->settings)['model'];
            $title = $target === null ? null : SchemaModel::query()->find($target)->label ?? null;

            $messages["fields.{$field->key}"] = 'You need View entries on '.($title ?? 'the linked model')." to fill in {$field->label}.";
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    /**
     * The display names of every file the page's file columns point at,
     * by uuid. File's site scope keeps another site's files out, and a
     * trashed or purged file is simply missing.
     *
     * @param  Collection<int, SchemaField>  $columns
     * @param  list<Entry>  $rows
     * @return array<string, string>
     */
    private function fileNames(Collection $columns, array $rows): array
    {
        $uuids = collect($rows)->flatMap(fn (Entry $entry) => $this->fileUuids($columns, $entry))->unique()->values();

        if ($uuids->isEmpty()) {
            return [];
        }

        /** @var array<string, string> */
        return File::query()->whereIn('uuid', $uuids)->pluck('original_name', 'uuid')->all();
    }

    /**
     * The file uuids an entry holds in these fields, one or many per field,
     * those inside blocks included.
     *
     * @param  Collection<int, SchemaField>  $columns
     * @return list<string>
     */
    private function fileUuids(Collection $columns, Entry $entry): array
    {
        return array_values($columns
            ->flatMap(fn (SchemaField $field) => FieldFiles::ids($field, $entry->fields[$field->key] ?? null))
            ->all());
    }

    /**
     * The fields shown as list columns: the ones the builder marked, or the
     * first three when nobody has, so a model built before that flag
     * existed still shows something.
     *
     * @return Collection<int, SchemaField>
     */
    private function listColumns(SchemaModel $model): Collection
    {
        $fields = $model->fields;
        $shown = $fields->where('shown_in_list', true)->values();

        return $shown->isNotEmpty() ? $shown : $fields->take(3)->values();
    }
}
