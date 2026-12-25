<?php

namespace Modules\Example;

use App\Models\SchemaModel;
use App\Schema\ModelToCheck;
use App\Schema\SchemaGuard;

/**
 * Keeps a model with the slug "kept_by_example" from being deleted.
 */
class KeptModelGuard implements SchemaGuard
{
    public function errors(ModelToCheck $change): array
    {
        return [];
    }

    public function deleteProblem(SchemaModel $model): ?string
    {
        return $model->slug === 'kept_by_example' ? 'The example module keeps this model.' : null;
    }
}
