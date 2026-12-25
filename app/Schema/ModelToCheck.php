<?php

namespace App\Schema;

use App\Models\SchemaModel;

/**
 * A model that is about to be made or changed, as a SchemaGuard sees it.
 */
final class ModelToCheck
{
    /**
     * @param  SchemaModel|null  $current  The model as it is saved, or null for a new one.
     * @param  ModelSchema  $desired  The model as it would become.
     */
    public function __construct(
        public readonly ?SchemaModel $current,
        public readonly ModelSchema $desired,
    ) {}
}
