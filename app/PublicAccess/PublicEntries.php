<?php

namespace App\PublicAccess;

use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotIndexedException;
use StarDust\Exception\InvalidCursorException;
use StarDust\Filter\Ast\FilterNode;
use StarDust\Filter\Ast\LeafNode;
use StarDust\Read\Entry;
use StarDust\Read\EntryPage;
use StarDust\Read\SortSpec;

/**
 * The one place that decides which entries of a public model anyone may
 * read. An entry is public when it is not in the trash and, when the model
 * has a "published" checkbox, when that box is ticked. PublicAccess says
 * which models are public, so ask it for the PublicModel first.
 *
 * Whoever asks has no account, so this never asks what a user may do. It
 * reads through EntryManager, which sees the current site only.
 *
 * StarDust refuses a filter on a field it hasn't finished indexing, with
 * one exception while the field has no slot yet and another while it fills
 * one. A model can only be made public once its checkbox is indexed, so that
 * happens only if a field was changed since. The caller gets the exception
 * and never the unfiltered entries, and says what suits it. A website shows
 * nothing, and an API answers that it should be asked again later.
 */
class PublicEntries
{
    public function __construct(private readonly EntryManager $entries) {}

    /**
     * One page of the model's public entries, newest first unless $sort says
     * otherwise. $match is more filters that must hold, on fields that are
     * filterable, and $select names the fields to read, as in EntryManager.
     *
     * @param  FilterNode|list<FilterNode>|null  $match
     * @param  list<string>|null  $select
     *
     * @throws InvalidCursorException when $cursor isn't one StarDust issued
     * @throws FieldNotFilterableException when a field it filters by has no slot yet
     * @throws FieldNotIndexedException when a field it filters by is still filling its slot
     */
    public function page(SchemaModel $model, PublicModel $public, ?string $cursor, int $size = 12, FilterNode|array|null $match = null, ?SortSpec $sort = null, ?array $select = null): EntryPage
    {
        $filters = $this->filters($model, $public);

        if ($filters === null) {
            return new EntryPage([], null, $size);
        }

        $match = $match instanceof FilterNode ? [$match] : ($match ?? []);

        return $this->entries->page($model, $cursor, match: [...$match, ...$filters], pageSize: $size, sort: $sort, select: $select);
    }

    /**
     * The public entry with this id, or null. An entry that exists and isn't
     * public answers the same as one that doesn't exist.
     */
    public function find(SchemaModel $model, PublicModel $public, int $id): ?Entry
    {
        $entry = $this->entries->get($model, $id);

        return $entry !== null && $this->isVisible($entry, $model, $public) ? $entry : null;
    }

    /**
     * Whether an entry already read is public, such as one another entry
     * links to. The same rule as page(), applied to the stored values.
     */
    public function isVisible(Entry $entry, SchemaModel $model, PublicModel $public): bool
    {
        if ($this->entries->isTrashed($entry)) {
            return false;
        }

        if ($public->publishedField === null) {
            return true;
        }

        $key = $this->key($model, $public->publishedField);

        return $key !== null && (int) ($entry->fields[$key] ?? 0) === 1;
    }

    /**
     * The filters that keep drafts out, or null when the published field is
     * gone and nothing can be shown safely.
     *
     * @return list<LeafNode>|null
     */
    private function filters(SchemaModel $model, PublicModel $public): ?array
    {
        if ($public->publishedField === null) {
            return [];
        }

        $key = $this->key($model, $public->publishedField);

        return $key === null ? null : [LeafNode::local($key, 'eq', 1)];
    }

    /**
     * The key of the model's field with this uuid, or null.
     */
    private function key(SchemaModel $model, string $uuid): ?string
    {
        /** @var SchemaField|null $field */
        $field = $model->fields->firstWhere('id', $uuid);

        return $field?->key;
    }
}
