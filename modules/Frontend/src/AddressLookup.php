<?php

namespace Modules\Frontend;

use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\PublicAccess\PublicEntries;
use App\PublicAccess\PublicModel;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotIndexedException;
use StarDust\Filter\Ast\LeafNode;
use StarDust\Read\Entry;

/**
 * Finds an entry by the slug in its address field. While StarDust can't
 * filter by a field the lookup needs, nothing is found and the reason is
 * reported.
 */
class AddressLookup
{
    /**
     * How many entries a lookup reads. A slug is unique among the entries not
     * in the trash, but StarDust compares text without regard to case, so a
     * few near matches may come back and the exact one is picked.
     */
    private const LOOKUP = 10;

    public function __construct(
        private readonly PublicEntries $public,
        private readonly EntryManager $entries,
    ) {}

    /**
     * The public entry with this slug, or null. It also holds when it was
     * last saved.
     */
    public function bySlug(SchemaModel $model, PublicModel $public, FrontendRoute $route, string $slug): ?Entry
    {
        $key = $this->key($model, $route);

        if ($key === null) {
            return null;
        }

        try {
            $page = $this->public->page($model, $public, null, self::LOOKUP, LeafNode::local($key, 'eq', $slug), select: [
                ...$model->fields->map(fn (SchemaField $field) => $field->key)->values()->all(),
                EntryManager::SAVED_AT_FIELD,
            ]);
        } catch (FieldNotIndexedException|FieldNotFilterableException $e) {
            report($e);

            return null;
        }

        foreach ($page->rows as $entry) {
            if (($entry->fields[$key] ?? null) === $slug) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Whether another entry that is not in the trash already has the slug,
     * published or not. $exceptId is the entry being saved, so it doesn't
     * clash with itself.
     */
    public function taken(SchemaModel $model, FrontendRoute $route, string $slug, ?int $exceptId): bool
    {
        $key = $this->key($model, $route);

        if ($key === null) {
            return false;
        }

        try {
            $page = $this->entries->page($model, match: LeafNode::local($key, 'eq', $slug), pageSize: self::LOOKUP);
        } catch (FieldNotIndexedException|FieldNotFilterableException $e) {
            report($e);

            return false;
        }

        foreach ($page->rows as $entry) {
            if ($entry->id !== $exceptId && ($entry->fields[$key] ?? null) === $slug) {
                return true;
            }
        }

        return false;
    }

    private function key(SchemaModel $model, FrontendRoute $route): ?string
    {
        /** @var SchemaField|null $field */
        $field = $model->fields->firstWhere('id', $route->slugField);

        return $field?->key;
    }
}
