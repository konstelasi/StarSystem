<?php

namespace App\Entries;

use StarDust\Filter\Ast\FilterNode;
use StarDust\Read\SortSpec;

/**
 * What the address of an entry list asks for, as far as StarDust can answer
 * it, together with what the page offers to choose from.
 */
final class EntryListQuery
{
    /**
     * @param  list<FilterNode>  $match  The filters to read with, all of which must hold.
     * @param  list<array<string, mixed>>  $fields  The fields the page can filter by.
     * @param  array<string, string|array<string, string>>  $values  The applied field filters, by field key.
     * @param  'draft'|'published'|null  $state  The applied state filter.
     * @param  string|null  $publishedKey  The key of the published box, on a public model that has one.
     * @param  bool  $stateWaits  Whether the published box can't be filtered on yet.
     * @param  list<string>  $sortable  The keys of the fields the list can be ordered by now.
     * @param  string  $sort  The order in force, as the address names it.
     * @param  SortSpec|null  $order  The same for StarDust, or null for newest first.
     */
    public function __construct(
        public readonly array $match,
        public readonly array $fields,
        public readonly array $values,
        public readonly ?string $state,
        public readonly ?string $publishedKey,
        public readonly bool $stateWaits,
        public readonly array $sortable,
        public readonly string $sort,
        public readonly ?SortSpec $order,
    ) {}
}
