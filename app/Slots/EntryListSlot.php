<?php

namespace App\Slots;

use App\Models\SchemaModel;

/**
 * Above a model's list of entries. The trash has none.
 */
final class EntryListSlot extends Slot
{
    public function __construct(public readonly SchemaModel $model) {}
}
