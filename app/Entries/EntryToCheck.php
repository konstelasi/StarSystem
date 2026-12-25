<?php

namespace App\Entries;

use App\Models\SchemaModel;

/**
 * An entry that is about to be saved, as an EntryCheck sees it. It holds
 * plain values by field key, so a change in how entries are stored doesn't
 * reach a module.
 */
final class EntryToCheck
{
    /**
     * @param  array<string, mixed>  $fields  The values to be saved.
     * @param  int|null  $entryId  Null for a new entry.
     * @param  array<string, mixed>|null  $stored  The values as they stand, null for a new entry.
     * @param  int|null  $by  The user id of whoever is saving, or null when no account is.
     */
    public function __construct(
        public readonly SchemaModel $model,
        public readonly array $fields,
        public readonly ?int $entryId,
        public readonly ?array $stored,
        public readonly ?int $by,
    ) {}
}
