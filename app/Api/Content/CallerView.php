<?php

namespace App\Api\Content;

use App\Api\ApiCaller;
use App\Api\Refusal;
use App\Entries\EntryManager;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicEntries;
use App\PublicAccess\PublicModel;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotIndexedException;
use StarDust\Exception\FieldNotSortableException;
use StarDust\Exception\InvalidCursorException;
use StarDust\Filter\Ast\FilterNode;
use StarDust\Read\Entry;
use StarDust\Read\EntryPage;
use StarDust\Read\SortSpec;

/**
 * What one caller may see of the site's entries, for the length of one
 * question. Every read of the content API goes through here, and so does a
 * website or a module that asks without a key.
 *
 * Which entries everyone may read is PublicEntries' to say. This only adds
 * the callers that see drafts as well.
 */
final class CallerView
{
    /** @var array<int, PublicModel>|null By model id. */
    private ?array $public = null;

    /** @var array<int, SchemaModel|null> By id. */
    private array $models = [];

    public function __construct(
        public readonly ApiCaller $caller,
        private readonly PublicAccess $access,
        private readonly PublicEntries $published,
        private readonly EntryManager $entries,
    ) {}

    public static function of(ApiCaller $caller): self
    {
        return app()->make(self::class, ['caller' => $caller]);
    }

    /**
     * The model with this name in addresses.
     *
     * @throws Refusal the same for a model that doesn't exist and one that is hidden
     */
    public function model(string $name): SchemaModel
    {
        $model = SchemaModel::query()->with('fields')->where('slug', $name)->where('status', SchemaModel::ACTIVE)->first();

        // The database ignores upper and lower case, and an address doesn't.
        if ($model === null || $model->slug !== $name || ! $this->caller->reaches($model->id)) {
            throw Refusal::modelNotFound();
        }

        return $this->models[$model->id] = $model;
    }

    /**
     * Every model the caller can reach, in the order of the admin.
     *
     * @return list<SchemaModel>
     */
    public function models(): array
    {
        $models = SchemaModel::query()->with('fields')->where('status', SchemaModel::ACTIVE)->orderBy('label')->get()
            ->filter(fn (SchemaModel $model) => $this->caller->reaches($model->id));

        foreach ($models as $model) {
            $this->models[$model->id] = $model;
        }

        return array_values($models->all());
    }

    /**
     * Reads these models together, so asking for each of them later is free.
     *
     * @param  list<int>  $ids
     */
    public function prepare(array $ids): void
    {
        $missing = array_values(array_diff(array_unique($ids), array_keys($this->models)));

        if ($missing === []) {
            return;
        }

        $this->models += array_fill_keys($missing, null);

        foreach (SchemaModel::query()->with('fields')->whereIn('id', $missing)->where('status', SchemaModel::ACTIVE)->get() as $model) {
            $this->models[$model->id] = $model;
        }
    }

    /**
     * The model with this id, or null when it is gone or being deleted. It
     * says nothing about whether the caller may know of it.
     */
    public function modelById(int $id): ?SchemaModel
    {
        $this->prepare([$id]);

        return $this->models[$id];
    }

    /**
     * Whether any entry of the model can be seen at all.
     */
    public function looksInto(SchemaModel $model): bool
    {
        return $this->caller->seesDrafts($model->id)
            || ($this->caller->sees($model->id) && $this->public($model) !== null);
    }

    /**
     * Whether the caller may see this entry. A caller that sees drafts sees
     * the trash too.
     */
    public function sees(SchemaModel $model, Entry $entry): bool
    {
        return $this->caller->seesDrafts($model->id)
            || ($this->caller->sees($model->id) && $this->isPublished($model, $entry))
            || $this->previews($model, $entry);
    }

    /**
     * Whether this is the entry the caller's preview token is for. It doesn't
     * count as published, so lists and hidden blocks stay as for anyone.
     */
    private function previews(SchemaModel $model, Entry $entry): bool
    {
        $preview = $this->caller->preview;

        return $preview !== null
            && $preview->modelId === $model->id
            && $preview->entryId === $entry->id
            && $this->public($model) !== null
            && ! $this->entries->isTrashed($entry);
    }

    /**
     * Whether everyone can read this entry now.
     */
    public function isPublished(SchemaModel $model, Entry $entry): bool
    {
        $public = $this->public($model);

        return $public !== null && $this->published->isVisible($entry, $model, $public);
    }

    public function public(SchemaModel $model): ?PublicModel
    {
        if ($this->public === null) {
            $this->public = [];

            foreach ($this->access->models() as $row) {
                $this->public[$row->modelId] = $row;
            }
        }

        return $this->public[$model->id] ?? null;
    }

    /**
     * One page of what the caller may see of the model.
     *
     * @param  list<FilterNode>  $match
     *
     * @throws Refusal
     */
    public function page(SchemaModel $model, array $match, ?SortSpec $sort, ?string $cursor, int $size, bool $trashed): EntryPage
    {
        $public = $this->public($model);

        try {
            $page = match (true) {
                $this->caller->seesDrafts($model->id) => $this->entries->page($model, $cursor, $trashed, match: $match, pageSize: $size, sort: $sort),
                // On a private model nothing is published.
                $public === null => new EntryPage([], null, $size),
                default => $this->published->page($model, $public, $cursor, $size, $match, $sort),
            };
        } catch (InvalidCursorException) {
            throw Refusal::cursor();
        } catch (FieldNotFilterableException|FieldNotIndexedException|FieldNotSortableException) {
            // The published box can't be filtered by for the moment, and a list
            // read without it would hold drafts.
            throw Refusal::unavailable(60);
        }

        return new EntryPage($this->whole($model, $page->rows, $trashed), $page->nextCursor, $page->pageSize);
    }

    /**
     * The same entries with everything stored on them. A page from StarDust
     * holds the model's fields only, without the version number and the time
     * of the last save. An entry saved in between is asked about
     * again, and left out when it no longer belongs here.
     *
     * @param  list<Entry>  $rows
     * @return list<Entry>
     */
    private function whole(SchemaModel $model, array $rows, bool $trashed): array
    {
        $whole = $rows === [] ? [] : $this->entries->getMany($model, array_map(fn (Entry $row) => $row->id, $rows));
        $kept = array_map(fn (Entry $row) => $whole[$row->id] ?? null, $rows);

        return array_values(array_filter($kept, fn (?Entry $entry) => $entry !== null
            && $this->entries->isTrashed($entry) === $trashed
            && $this->sees($model, $entry)));
    }
}
