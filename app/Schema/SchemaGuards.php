<?php

namespace App\Schema;

use App\Hooks\ExtensionPoint;
use App\Models\SchemaModel;

/**
 * Every guard the builder asks before it changes or deletes a model.
 *
 * @extends ExtensionPoint<SchemaGuard>
 */
final class SchemaGuards extends ExtensionPoint
{
    protected function type(): string
    {
        return SchemaGuard::class;
    }

    /**
     * @return list<array{field_uuid: ?string, message: string}>
     */
    public function errors(?SchemaModel $current, ModelSchema $desired): array
    {
        $errors = [];

        foreach ($this->added() as $guard) {
            $errors = [...$errors, ...$guard->errors($current, $desired)];
        }

        return $errors;
    }

    /**
     * The first reason a guard gives, or null when none has one.
     */
    public function deleteProblem(SchemaModel $model): ?string
    {
        foreach ($this->added() as $guard) {
            if (($problem = $guard->deleteProblem($model)) !== null) {
                return $problem;
            }
        }

        return null;
    }
}
