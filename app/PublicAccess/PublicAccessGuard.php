<?php

namespace App\PublicAccess;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Schema\ModelSchema;
use App\Schema\SchemaGuard;

/**
 * What the builder may not do to a public model. The checkbox that publishes
 * an entry has to stay an optional checkbox StarDust can filter on, and the
 * model can't be deleted while anyone may read it.
 */
final class PublicAccessGuard implements SchemaGuard
{
    public function __construct(private readonly PublicAccess $access) {}

    public function errors(?SchemaModel $current, ModelSchema $desired): array
    {
        $uuid = $current === null ? null : $this->access->forModel($current)?->publishedField;

        if ($current === null || $uuid === null) {
            return [];
        }

        /** @var SchemaField $saved */
        $saved = $current->fields->firstWhere('id', $uuid);
        $now = $desired->field($uuid);

        $message = match (true) {
            $now === null => "\"{$saved->label}\" is the switch that publishes an entry, so it can't be removed.",
            $now->type !== $saved->type => "\"{$saved->label}\" is the switch that publishes an entry, so its type can't change.",
            $now->required => "\"{$saved->label}\" is the switch that publishes an entry, so it can't become required.",
            ! $now->filterable => "\"{$saved->label}\" is the switch that publishes an entry, so it must stay filterable.",
            default => null,
        };

        return $message === null ? [] : [['field_uuid' => $uuid, 'message' => $message]];
    }

    public function deleteProblem(SchemaModel $model): ?string
    {
        return $this->access->forModel($model) === null ? null : 'The site makes this model public. Stop that first.';
    }
}
