<?php

namespace App\Slots;

use App\Models\SchemaModel;

/**
 * Beside the form of an entry.
 */
final class EntryFormSlot extends Slot
{
    /**
     * @param  int|null  $entryId  Null for a new entry.
     */
    public function __construct(
        public readonly SchemaModel $model,
        public readonly ?int $entryId,
    ) {}
}
