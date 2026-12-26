<?php

namespace App\Entries;

use App\Blocks\BlockList;
use App\Hooks\HookRegistry;
use App\Models\EntryProposal;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Modules\SafeMode;
use App\Schema\FieldTypes\FieldTypeRegistry;
use App\Schema\OptionsSource;
use App\StarDust\StarDustService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use StarDust\Exception\EntryNotFoundException;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotIndexedException;
use StarDust\Exception\InvalidCursorException;
use StarDust\Exception\RetypeInProgressException;
use StarDust\Exception\UncoercibleSlotValueException;
use StarDust\Filter\Ast\AndNode;
use StarDust\Filter\Ast\FilterNode;
use StarDust\Filter\Ast\LeafNode;
use StarDust\Filter\Ast\TypedValue;
use StarDust\Read\Cursor;
use StarDust\Read\Entry;
use StarDust\Read\EntryPage;
use StarDust\Read\SortDirection;
use StarDust\Read\SortSpec;
use Throwable;

/**
 * Entry reads and writes for a model, on top of the thin StarDustService
 * wrapper. Owns the conventions StarDust itself knows nothing about: the
 * reserved trash flag and the version number every entry carries. A save
 * keeps what it replaces (EntryVersions), and every write that succeeds is
 * announced as an EntryWritten.
 */
class EntryManager
{
    /**
     * StarDust has no restore, so moving an entry to the trash sets this
     * field instead of using StarDust's own delete: 0 while the entry is
     * active, the Unix time it was trashed once it is, which the purge
     * reads to empty the trash after the configured days.
     *
     * Reserved: SchemaDiff refuses a builder-entered key starting with "_",
     * so this never collides with a real field.
     */
    public const TRASH_FIELD = '_trashed';

    /**
     * Who made the entry and who last saved it, as user ids. Reserved the
     * same way as the trash flag. An entry written before these existed has
     * neither, and stays that way.
     */
    public const CREATED_BY_FIELD = '_created_by';

    public const UPDATED_BY_FIELD = '_updated_by';

    /**
     * The API key that saved the entry last, when a key did and not a person.
     */
    public const UPDATED_BY_KEY_FIELD = '_updated_by_key';

    /**
     * How often the entry has been saved with a change, starting at 1, and
     * the Unix time of the last such save. An entry written before these
     * existed counts as version 1, saved at an unknown time.
     */
    public const VERSION_FIELD = '_version';

    public const SAVED_AT_FIELD = '_saved_at';

    /**
     * Values a trashed entry carries outside their fields, by field id,
     * because StarDust no longer accepts them there. It is never registered
     * as a field, so StarDust keeps it in the entry as it is.
     */
    public const SET_ASIDE_FIELD = '_set_aside';

    /**
     * Seconds a save may hold its entry before another one goes ahead. A
     * waiting save waits as long, so one that died never makes it fail.
     */
    private const LOCK_SECONDS = 10;

    public const PAGE_SIZE = 50;

    /** How many announced writes may sit inside one another's listeners. */
    private const MOST_NESTED = 5;

    /** How many listeners' writes the current one is inside. */
    private static int $nesting = 0;

    public function __construct(
        private readonly StarDustService $stardust,
        private readonly FieldTypeRegistry $types,
        private readonly EntryVersions $versions,
    ) {}

    /**
     * @param  array<string, mixed>  $fields
     * @param  int|null  $userId  Who is creating it. Without one the entry has no author.
     * @param  int|null  $keyId  The API key creating it, when a program does.
     */
    public function create(SchemaModel $model, array $fields, ?int $userId = null, ?int $keyId = null): int
    {
        // Written before the field is promoted to filterable, the same
        // order the builder itself uses for a brand-new field: an
        // unmapped value now, backfilled once the promotion below queues
        // it, rather than a filterable-but-unassigned field racing its
        // own first write for a slot.
        $entryId = $this->stardust->writeEntry($model->stardust_model_id, [
            ...$fields,
            self::TRASH_FIELD => 0,
            self::VERSION_FIELD => 1,
            ...($userId === null ? [] : [self::CREATED_BY_FIELD => $userId]),
            ...$this->savedNow($userId, $keyId),
        ]);

        $this->index(fn () => $this->stardust->ensureTrashField($model->stardust_model_id));

        // Filterable, so a list can ask for the entries one person made.
        if ($userId !== null) {
            $this->index(fn () => $this->stardust->ensureReservedIntField($model->stardust_model_id, self::CREATED_BY_FIELD));
        }

        $this->announce(new EntryWritten($model, $entryId, EntryChange::Created, $userId));

        return $entryId;
    }

    /**
     * Makes a reserved field filterable after an entry was written. A failure
     * must not fail the request, or the person saves the same entry twice.
     * The next entry tries again, and the value is in this one already.
     *
     * @param  Closure(): void  $work
     */
    private function index(Closure $work): void
    {
        try {
            $work();
        } catch (RetypeInProgressException) {
            // Another request is doing it.
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function get(SchemaModel $model, int $entryId): ?Entry
    {
        return $this->stardust->getEntry($model->stardust_model_id, $entryId);
    }

    /**
     * Several of the model's entries by id, keyed by id. Trashed entries are
     * returned, and ids that aren't this model's on this site are left out.
     *
     * @param  list<int>  $ids
     * @return array<int, Entry>
     */
    public function getMany(SchemaModel $model, array $ids): array
    {
        return $this->stardust->getEntries($model->stardust_model_id, $ids);
    }

    /**
     * Whether the model holds any entry, trashed ones included.
     */
    public function hasEntries(SchemaModel $model): bool
    {
        return $this->stardust->listEntries($model->stardust_model_id, pageSize: 1)->rows !== [];
    }

    /**
     * A full replace, but never of the reserved fields: the trash flag and
     * who made the entry carry forward, since a plain update would otherwise
     * clear them. What the entry held is kept as a version first. Who saved it
     * last becomes $userId or $keyId, or nobody when both are null, which is
     * StarSystem doing it by itself.
     *
     * Values that change nothing are not written, make no version and are not
     * announced.
     *
     * @param  array<string, mixed>  $fields
     * @param  int|null  $basedOn  The version these values were made from. Null saves whatever happened since.
     * @return int The entry's version after the save.
     *
     * @throws EntryChangedException when the entry has moved on from $basedOn
     */
    public function update(SchemaModel $model, int $entryId, array $fields, ?int $userId = null, ?int $basedOn = null, ?int $keyId = null): int
    {
        [$version, $saved] = $this->alone($entryId, fn () => $this->replace($model, $entryId, $fields, $userId, $basedOn, $keyId));

        if ($saved) {
            $this->announce(new EntryWritten($model, $entryId, EntryChange::Updated, $userId));
        }

        return $version;
    }

    /**
     * The old values are kept before the new ones are written, so a save cut
     * off in between leaves a spare copy and never loses a version.
     *
     * @param  array<string, mixed>  $fields
     * @return array{int, bool} The version after it, and whether anything was written.
     */
    private function replace(SchemaModel $model, int $entryId, array $fields, ?int $userId, ?int $basedOn, ?int $keyId): array
    {
        $existing = $this->get($model, $entryId) ?? throw new EntryNotFoundException("Entry {$entryId} was not found.");
        $version = $this->version($existing);

        if ($basedOn !== null && $basedOn !== $version) {
            throw new EntryChangedException($existing, $basedOn, $version);
        }

        $before = [...$existing->fields, ...$this->normalizeFields($model, $existing->fields)];
        $changed = $this->changedKeys($model, $before, $fields);

        if ($changed === []) {
            // A field that takes several since its value was stored as one
            // still gets its list, which is no change worth a version.
            foreach ($fields as $key => $value) {
                if (is_array($value) && $value !== [] && ! is_array($existing->fields[$key] ?? null)) {
                    $this->stardust->updateEntry($model->stardust_model_id, $entryId, [...$existing->fields, ...$fields]);

                    break;
                }
            }

            return [$version, false];
        }

        $this->versions->keep($model, $entryId, $version, $before, $changed, $this->updatedBy($existing), $this->updatedByKey($existing), $this->savedAt($existing)?->getTimestamp());

        $createdBy = $this->createdBy($existing);

        $this->stardust->updateEntry($model->stardust_model_id, $entryId, [
            ...$fields,
            self::TRASH_FIELD => $existing->fields[self::TRASH_FIELD] ?? 0,
            self::VERSION_FIELD => $version + 1,
            ...($createdBy === null ? [] : [self::CREATED_BY_FIELD => $createdBy]),
            ...$this->savedNow($userId, $keyId),
        ]);

        return [$version + 1, true];
    }

    /**
     * The keys whose values differ, asked only of the model's own fields and
     * of what is being saved. An empty value is the same as none.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    public function changedKeys(SchemaModel $model, array $before, array $after): array
    {
        $keys = array_unique([...$model->fields->pluck('key')->all(), ...array_keys($after)]);

        return array_values(array_filter($keys, fn (string $key) => BlockList::comparable($before[$key] ?? null) !== BlockList::comparable($after[$key] ?? null)));
    }

    /**
     * Runs $work while no other request writes this entry, so two saves can't
     * both read the same version and then both replace it.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function alone(int $entryId, Closure $work): mixed
    {
        return Cache::lock("entry-write:{$entryId}", self::LOCK_SECONDS)->block(self::LOCK_SECONDS, $work);
    }

    /**
     * @return array<string, int>
     */
    private function savedNow(?int $userId, ?int $keyId): array
    {
        return [
            self::SAVED_AT_FIELD => CarbonImmutable::now()->getTimestamp(),
            ...($userId === null ? [] : [self::UPDATED_BY_FIELD => $userId]),
            ...($keyId === null ? [] : [self::UPDATED_BY_KEY_FIELD => $keyId]),
        ];
    }

    /**
     * Moves an entry to the trash, carrying every other value forward.
     *
     * @param  int|null  $by  Who is doing it, for whoever hears of the write.
     * @param  int|null  $basedOn  The version the caller read. Null trashes whatever happened since.
     *
     * @throws EntryChangedException when the entry has moved on from $basedOn
     */
    public function trash(SchemaModel $model, Entry $entry, ?int $by = null, ?int $basedOn = null): void
    {
        $this->alone($entry->id, fn () => $this->putInTrash($model, $entry, $basedOn));

        $this->announce(new EntryWritten($model, $entry->id, EntryChange::Trashed, $by));
    }

    /**
     * Takes an entry back out of the trash. A value its field no longer
     * accepts is left out, and stays in the entry's history.
     *
     * @param  array<string, mixed>  $instead  Values to come back with in place of the old ones, by field key.
     * @param  int|null  $keyId  The API key doing it.
     * @return array<string, string> What was left out, as text, by field label.
     *
     * @throws EntryChangedException when it left the trash or changed since $entry was read
     */
    public function restore(SchemaModel $model, Entry $entry, ?int $by = null, array $instead = [], ?int $keyId = null): array
    {
        $left = $this->alone($entry->id, fn () => $this->takeFromTrash($model, $entry, $by, $instead, $keyId));

        $this->announce(new EntryWritten($model, $entry->id, EntryChange::Restored, $by));

        return $left;
    }

    /**
     * The values as a restore would put them back: those set aside return to
     * their fields, under the keys the fields have now. One whose field is
     * gone is dropped.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function withSetAside(SchemaModel $model, array $fields): array
    {
        $aside = (array) ($fields[self::SET_ASIDE_FIELD] ?? []);
        unset($fields[self::SET_ASIDE_FIELD]);

        foreach ($aside as $id => $value) {
            $field = $model->fields->firstWhere('id', $id) ?? $model->fields->firstWhere('key', $id);

            if ($field !== null) {
                $fields[$field->key] = $value;
            }
        }

        return $fields;
    }

    /**
     * Read again before it is written back, so a save that landed after the
     * caller read the entry isn't undone.
     */
    private function putInTrash(SchemaModel $model, Entry $entry, ?int $basedOn): void
    {
        $current = $this->get($model, $entry->id) ?? $entry;
        $version = $this->version($current);

        if ($basedOn !== null && $basedOn !== $version) {
            throw new EntryChangedException($current, $basedOn, $version);
        }

        $fields = $current->fields;
        $fields[self::TRASH_FIELD] = CarbonImmutable::now()->getTimestamp();

        try {
            $this->stardust->updateEntry($model->stardust_model_id, $entry->id, $fields);
        } catch (UncoercibleSlotValueException $e) {
            $unfit = $this->stardust->unfit($model->stardust_model_id, $fields) ?: throw $e;

            foreach ($unfit as $name) {
                $id = $model->fields->firstWhere('key', $name)->id ?? $name;
                $fields[self::SET_ASIDE_FIELD][$id] = $fields[$name];
                unset($fields[$name]);
            }

            $this->stardust->updateEntry($model->stardust_model_id, $entry->id, $fields);
        }
    }

    /**
     * The entry has to be in the trash still, and at the version the caller
     * read, since what it comes back with was decided from that copy.
     *
     * @param  array<string, mixed>  $instead
     * @return array<string, string>
     *
     * @throws EntryChangedException
     */
    private function takeFromTrash(SchemaModel $model, Entry $entry, ?int $by, array $instead, ?int $keyId): array
    {
        $existing = $this->get($model, $entry->id) ?? $entry;

        if (! $this->isTrashed($existing) || $this->version($existing) !== $this->version($entry)) {
            throw new EntryChangedException($existing, $this->version($entry), $this->version($existing));
        }

        $old = [...$this->withSetAside($model, $existing->fields), self::TRASH_FIELD => 0];
        $fields = [...$old, ...$instead];

        if ($instead === []) {
            try {
                $this->stardust->updateEntry($model->stardust_model_id, $entry->id, $fields);

                return [];
            } catch (UncoercibleSlotValueException $e) {
                $unfit = $this->stardust->unfit($model->stardust_model_id, $fields) ?: throw $e;
            }
        } else {
            $unfit = $this->stardust->unfit($model->stardust_model_id, $fields);
        }

        $version = $this->version($existing);
        $this->versions->keep($model, $entry->id, $version, $old, array_values(array_unique([...$unfit, ...array_keys($instead)])), $this->updatedBy($existing), $this->updatedByKey($existing), $this->savedAt($existing)?->getTimestamp());

        $left = [];
        foreach ($unfit as $name) {
            $value = $fields[$name];
            $text = is_array($value) ? implode(', ', array_filter($value, is_scalar(...))) : (string) $value;
            $left[$model->fields->firstWhere('key', $name)->label ?? $name] = mb_substr($text, 0, 80);
            unset($fields[$name]);
        }

        unset($fields[self::UPDATED_BY_KEY_FIELD]);
        $this->stardust->updateEntry($model->stardust_model_id, $entry->id, [
            ...$fields,
            self::VERSION_FIELD => $version + 1,
            ...$this->savedNow($by, $keyId),
        ]);

        return $left;
    }

    /**
     * Deletes a trashed entry for good: StarDust's delete has no restore.
     * Its versions go too. The entry is read again first, so one that was
     * restored since the caller read it stays.
     *
     * @return bool False when it was gone or no longer in the trash.
     */
    public function delete(SchemaModel $model, Entry $entry, ?int $by = null): bool
    {
        $deleted = $this->alone($entry->id, function () use ($model, $entry) {
            $current = $this->get($model, $entry->id);

            if ($current === null || ! $this->isTrashed($current)) {
                return false;
            }

            $this->stardust->deleteEntry($model->stardust_model_id, $entry->id);
            $this->versions->forget($entry->id);
            EntryProposal::forget($entry->id);

            return true;
        });

        if ($deleted) {
            $this->announce(new EntryWritten($model, $entry->id, EntryChange::Deleted, $by));
        }

        return $deleted;
    }

    /**
     * Removes every earlier version of an entry and whatever was proposed for
     * it, and leaves the entry itself as it is. It waits for a save under way,
     * which would keep one more.
     *
     * @return int How many versions were removed.
     */
    public function forgetVersions(int $entryId): int
    {
        return $this->alone($entryId, function () use ($entryId) {
            EntryProposal::forget($entryId);

            return $this->versions->forget($entryId);
        });
    }

    /**
     * The entry is stored by now, so a listener that throws is noted and
     * doesn't turn a good save into an error. A listener may save entries
     * itself, so announcing stops at a depth, or two modules could keep each
     * other busy forever.
     */
    private function announce(EntryWritten $event): void
    {
        if (self::$nesting > self::MOST_NESTED) {
            Log::warning('An entry write was not announced, because '.self::MOST_NESTED.' others were nested around it.', ['model' => $event->model->id, 'entry' => $event->entryId]);

            return;
        }

        self::$nesting++;

        try {
            foreach (app(HookRegistry::class)->extensions(EntryWritten::class) as $added) {
                try {
                    /** @var Closure(EntryWritten): mixed $listener */
                    $listener = $added->extension;
                    $listener($event);
                } catch (Throwable $e) {
                    if ($added->owner === null) {
                        report($e);
                    } else {
                        app(SafeMode::class)->note($added->owner->slug, 'Its listener for saved entries failed: '.SafeMode::describe($e), $e);
                    }
                }
            }
        } finally {
            self::$nesting--;
        }
    }

    /**
     * The user id of whoever made the entry, or null for one written before
     * authors were kept.
     */
    public function createdBy(Entry $entry): ?int
    {
        return $this->wholeNumber($entry->fields[self::CREATED_BY_FIELD] ?? null);
    }

    /**
     * The user id of whoever saved the entry last, or null if unknown.
     */
    public function updatedBy(Entry $entry): ?int
    {
        return $this->wholeNumber($entry->fields[self::UPDATED_BY_FIELD] ?? null);
    }

    /**
     * The id of the API key that saved the entry last, or null when a person
     * or StarSystem itself did.
     */
    public function updatedByKey(Entry $entry): ?int
    {
        return $this->wholeNumber($entry->fields[self::UPDATED_BY_KEY_FIELD] ?? null);
    }

    /**
     * The number of the entry's latest version, to be sent back as $basedOn
     * with the values made from it.
     */
    public function version(Entry $entry): int
    {
        return max(1, (int) ($entry->fields[self::VERSION_FIELD] ?? 1));
    }

    /**
     * When the entry was last saved with a change, or null for one saved
     * before that was kept.
     */
    public function savedAt(Entry $entry): ?CarbonImmutable
    {
        $time = (int) ($entry->fields[self::SAVED_AT_FIELD] ?? 0);

        return $time > 0 ? CarbonImmutable::createFromTimestamp($time) : null;
    }

    private function wholeNumber(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    public function isTrashed(Entry $entry): bool
    {
        return (int) ($entry->fields[self::TRASH_FIELD] ?? 0) > 0;
    }

    public function trashedAt(Entry $entry): ?CarbonImmutable
    {
        return $this->isTrashed($entry)
            ? CarbonImmutable::createFromTimestamp((int) $entry->fields[self::TRASH_FIELD])
            : null;
    }

    /**
     * One page of the model's active entries, or of its trash, newest
     * first, from $cursor (the previous page's nextCursor) on. Sorting by
     * id keeps StarDust on an index scan however many entries there are.
     *
     * StarDust refuses a filter on a field it hasn't finished indexing,
     * which the trash field is from a model's first entry until the next
     * tick, and the creator field is from the first entry anyone made. Until
     * then the page is read without that filter and the rows it would have
     * removed are dropped here, so a page can come back short; the cursor
     * still moves on correctly. $createdBy asks for one person's entries.
     * $match is more filters the caller already knows StarDust can run, all
     * of which must hold. $pageSize defaults to PAGE_SIZE and $sort to newest
     * first. A cursor only works with the sort it was made under.
     *
     * $select names the fields to read. Without it an entry holds the model's
     * own fields, and not when it was saved, which has to be asked for.
     *
     * @param  FilterNode|list<FilterNode>|null  $match
     * @param  list<string>|null  $select
     *
     * @throws InvalidCursorException when $cursor isn't one StarDust issued
     * @throws FieldNotFilterableException when $match names a field that has no slot yet
     * @throws FieldNotIndexedException when $match names a field that is still filling its slot
     */
    public function page(SchemaModel $model, ?string $cursor = null, bool $trashed = false, ?int $createdBy = null, FilterNode|array|null $match = null, ?int $pageSize = null, ?SortSpec $sort = null, ?array $select = null): EntryPage
    {
        $indexed = $this->trashIndexed($model);
        $authorIndexed = $createdBy === null || $this->createdByIndexed($model);

        $filters = array_values(array_filter([
            $indexed ? LeafNode::local(self::TRASH_FIELD, $trashed ? 'gt' : 'eq', 0) : null,
            $createdBy !== null && $authorIndexed ? LeafNode::local(self::CREATED_BY_FIELD, 'eq', $createdBy) : null,
            ...(is_array($match) ? $match : [$match]),
        ]));

        if (array_filter($filters, $this->equalsText(...)) !== []) {
            $filters = array_map($this->asRange(...), $filters);
        }

        $page = $this->stardust->listEntries(
            $model->stardust_model_id,
            filter: match (count($filters)) {
                0 => null,
                1 => $filters[0],
                default => new AndNode($filters),
            },
            sort: $sort ?? SortSpec::byId(SortDirection::Desc),
            pageSize: $pageSize ?? self::PAGE_SIZE,
            cursor: $cursor === null ? null : new Cursor($cursor),
            // The two that a page may have to be sorted out by below.
            select: $select === null ? null : array_values(array_unique([...$select, self::TRASH_FIELD, self::CREATED_BY_FIELD])),
        );

        if ($indexed && $authorIndexed) {
            return $page;
        }

        // Whatever StarDust couldn't filter yet is dropped here instead.
        return new EntryPage(
            array_values(array_filter($page->rows, fn (Entry $entry) => ($indexed || $this->isTrashed($entry) === $trashed)
                && ($authorIndexed || $this->createdBy($entry) === $createdBy))),
            $page->nextCursor,
            $page->pageSize,
        );
    }

    private function equalsText(FilterNode $filter): bool
    {
        return $filter instanceof LeafNode && $filter->operator === 'eq' && is_string($filter->value?->value);
    }

    /**
     * StarDust starts a filtered read from the first number a filter asks to
     * equal. A flag such as "not in the trash" holds for nearly every entry, so
     * a lookup by a text would read them all. A range from the number to itself
     * holds for the same entries and lets the read start from the text.
     */
    private function asRange(FilterNode $filter): FilterNode
    {
        if (! $filter instanceof LeafNode || $filter->operator !== 'eq' || ! is_int($filter->value?->value)) {
            return $filter;
        }

        return new LeafNode('between', $filter->field, new TypedValue([$filter->value->value, $filter->value->value]));
    }

    /**
     * One page of the model's active entries for a relation field to pick
     * from, newest first. $q narrows it to the entries whose $labelField
     * starts with it, which StarDust can do only for text it has indexed, so
     * `searchable` says whether $q was used at all.
     *
     * @return array{page: EntryPage, searchable: bool}
     *
     * @throws InvalidCursorException when $cursor isn't one StarDust issued
     */
    public function lookup(SchemaModel $model, SchemaField $labelField, ?string $q, ?string $cursor): array
    {
        $described = $this->stardust->describeModel($model->stardust_model_id)?->field($labelField->key);
        $searchable = $described !== null && $described->declaredType === 'string' && $described->isIndexed;

        $q = trim((string) $q);
        $match = $searchable && $q !== '' ? LeafNode::local($labelField->key, 'prefix', $q) : null;

        return ['page' => $this->page($model, $cursor, match: $match), 'searchable' => $searchable];
    }

    /**
     * Up to $limit of the model's entries trashed at or before $cutoff (a
     * Unix time), for the purge. Needs the trash field indexed.
     *
     * @return list<Entry>
     */
    public function trashedBefore(SchemaModel $model, int $cutoff, int $limit): array
    {
        return $this->stardust->listEntries(
            $model->stardust_model_id,
            filter: LeafNode::local(self::TRASH_FIELD, 'between', [1, $cutoff]),
            pageSize: $limit,
        )->rows;
    }

    /**
     * Whether StarDust can filter on the creator field yet.
     */
    public function createdByIndexed(SchemaModel $model): bool
    {
        return $this->stardust->describeModel($model->stardust_model_id)?->field(self::CREATED_BY_FIELD)->isIndexed ?? false;
    }

    /**
     * Whether StarDust can filter on the trash field yet.
     */
    public function trashIndexed(SchemaModel $model): bool
    {
        return $this->stardust->describeModel($model->stardust_model_id)?->field(self::TRASH_FIELD)->isIndexed ?? false;
    }

    /**
     * Laravel validation rules for a model's fields, keyed by field key
     * (and "key.*" for list-shaped fields). A field whose type isn't
     * installed, as when its module is off, has none.
     *
     * $held is what the entry holds already. A choice that was since removed
     * from the list stays allowed there, so it never blocks another edit.
     *
     * @param  array<array-key, mixed>  $held
     * @return array<string, list<mixed>>
     */
    public function rulesFor(SchemaModel $model, array $held = []): array
    {
        $rules = [];

        foreach ($model->fields as $field) {
            $type = $this->types->find($field->type);

            if ($type === null) {
                continue;
            }

            $settings = $type->resolveSettings($field->settings ?? []);

            // A block or a file the entry already has isn't refused again.
            if ($field->type === 'blocks') {
                $settings['held'] = $held[$field->key] ?? null;
            }

            if (isset($settings['options'])) {
                $settings['options'] = OptionsSource::withHeld($settings['options'], $held[$field->key] ?? null);
            }

            foreach ($type->rules($settings, $field->required) as $suffix => $fieldRules) {
                $rules[$field->key.$suffix] = $fieldRules;
            }
        }

        return $rules;
    }

    /**
     * A stored value the way the form would send it, which is what the rules
     * of a field expect: a date without a time, and a list wherever the field
     * takes several.
     */
    public function submitted(SchemaField $field, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        // Its list is the value, so a single block is not unwrapped below.
        if ($field->type === 'blocks') {
            return BlockList::read($value);
        }

        $settings = $this->types->get($field->type)->resolveSettings($field->settings ?? []);

        if ($field->type === 'datetime' && ($settings['date_only'] ?? false) && is_string($value)) {
            return substr($value, 0, 10);
        }

        $several = $field->type === 'checkboxes' || ($settings['multiple'] ?? false) === true;

        return match (true) {
            $several && ! is_array($value) => [$value],
            ! $several && is_array($value) && count($value) === 1 => reset($value),
            default => $value,
        };
    }

    /**
     * The submitted values in the shape StarDust stores, dropping any key
     * that isn't one of the model's fields. A value of a field whose type
     * isn't installed passes unchanged, so writing it back keeps it.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function normalizeFields(SchemaModel $model, array $input): array
    {
        $fields = [];

        foreach ($model->fields as $field) {
            if (! array_key_exists($field->key, $input)) {
                continue;
            }

            $type = $this->types->find($field->type);

            $fields[$field->key] = $type === null
                ? $input[$field->key]
                : $type->normalize($input[$field->key], $type->resolveSettings($field->settings ?? []));
        }

        return $fields;
    }
}
