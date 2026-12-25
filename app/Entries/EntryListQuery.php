<?php

namespace App\Entries;

use StarDust\Filter\Ast\FilterNode;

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
     */
    public function __construct(
        public readonly array $match,
        public readonly array $fields,
        public readonly array $values,
        public readonly ?string $state,
        public readonly ?string $publishedKey,
        public readonly bool $stateWaits,
    ) {}
}
