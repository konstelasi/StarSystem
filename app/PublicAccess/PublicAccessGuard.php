<?php

namespace App\PublicAccess;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Schema\ModelToCheck;
use App\Schema\SchemaGuard;

/**
 * What the builder may not do to a public model. The checkbox that publishes
 * an entry has to stay an optional checkbox StarDust can filter on, and the
 * model can't be deleted while anyone may read it.
 */
final class PublicAccessGuard implements SchemaGuard
{
    public function __construct(private readonly PublicAccess $access) {}

    public function errors(ModelToCheck $change): array
    {
        [$current, $desired] = [$change->current, $change->desired];
        $uuid = $current === null ? null : $this->access->forModel($current)?->publishedField;

        if ($current === null || $uuid === null) {
            return [];
        }

        /** @var SchemaField $saved */
        $saved = $current->fields->firstWhere('id', $uuid);
        $now = $desired->field($uuid);

        $instead = ' Choose another published box, or none, under Public access first.';

        $message = match (true) {
            $now === null => "\"{$saved->label}\" publishes the entries of this model, so it can't be removed.{$instead}",
            $now->type !== $saved->type => "\"{$saved->label}\" publishes the entries of this model, so its type can't change.{$instead}",
            $now->required => "\"{$saved->label}\" publishes the entries of this model, so it can't become required.{$instead}",
            ! $now->filterable => "\"{$saved->label}\" publishes the entries of this model, so it must stay filterable.{$instead}",
            default => null,
        };

        return $message === null ? [] : [['field_uuid' => $uuid, 'message' => $message]];
    }

    public function deleteProblem(SchemaModel $model): ?string
    {
        return $this->access->forModel($model) === null ? null : 'Anyone can read the entries of this model. Make it private under Public access first.';
    }
}
