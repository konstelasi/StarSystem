<?php

namespace App\Schema;

use App\Models\SchemaModel;

/**
 * Something that depends on a model staying as it is, asked before the
 * builder changes or deletes the model. Add one with SchemaGuards::add().
 */
interface SchemaGuard
{
    /**
     * What the new schema would break. A field's uuid puts the message on
     * that field, and null puts it on the model. Asked for a new model too,
     * which an import or a copy also makes.
     *
     * @return list<array{field_uuid: ?string, message: string}>
     */
    public function errors(ModelToCheck $change): array;

    /**
     * Why the model can't be deleted, or null when it can.
     */
    public function deleteProblem(SchemaModel $model): ?string;
}
