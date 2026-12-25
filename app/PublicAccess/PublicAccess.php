<?php

namespace App\PublicAccess;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Sites\CurrentSite;
use App\StarDust\StarDustService;
use Closure;

/**
 * Which of the site's models anyone may read without signing in, kept in the
 * current site's settings under `public_access.models`. A model that isn't
 * listed is private.
 *
 * It sits in the settings, and not on each model, so copying or importing a
 * model never makes the copy public. A row whose model has gone, or whose
 * published field can no longer do its job, is left out when read, so that
 * model is private again. Reading it without its field would show every draft.
 */
final class PublicAccess
{
    public function __construct(
        private readonly CurrentSite $site,
        private readonly StarDustService $stardust,
    ) {}

    /**
     * The public models, in the order they were made public.
     *
     * @return list<PublicModel>
     */
    public function models(): array
    {
        $rows = $this->stored();

        if ($rows === []) {
            return [];
        }

        $models = SchemaModel::query()
            ->whereIn('id', array_map(fn (PublicModel $row) => $row->modelId, $rows))
            ->where('status', SchemaModel::ACTIVE)
            ->pluck('id')
            ->flip();

        $published = array_values(array_filter(array_map(fn (PublicModel $row) => $row->publishedField, $rows)));
        $fields = $published === [] ? collect() : SchemaField::query()->whereIn('id', $published)->get()->keyBy('id');

        return array_values(array_filter($rows, fn (PublicModel $row) => $models->has($row->modelId)
            && ($row->publishedField === null || $this->fieldProblem($row, $fields->get($row->publishedField)) === null)));
    }

    /**
     * Why each model that was made public is private all the same, by model
     * id. That happens when its published field is gone or has changed without
     * the builder, such as after a repair of the database.
     *
     * @return array<int, string>
     */
    public function lost(): array
    {
        $working = array_map(fn (PublicModel $row) => $row->modelId, $this->models());
        $lost = [];

        foreach ($this->stored() as $row) {
            if ($row->publishedField !== null && ! in_array($row->modelId, $working, true)) {
                $lost[$row->modelId] = (string) $this->fieldProblem($row, SchemaField::query()->find($row->publishedField));
            }
        }

        return $lost;
    }

    /**
     * How the model is public, or null when it is private.
     */
    public function forModel(SchemaModel|int $model): ?PublicModel
    {
        $id = $model instanceof SchemaModel ? $model->id : $model;

        foreach ($this->models() as $row) {
            if ($row->modelId === $id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * What stops the model from being made public this way, in sentences for
     * the admin. Empty when nothing does.
     *
     * @return list<string>
     */
    public function problems(PublicModel $row): array
    {
        $model = SchemaModel::query()->find($row->modelId);

        if ($model === null || $model->isDeleting()) {
            return ["This model doesn't exist or is being deleted."];
        }

        if ($row->publishedField === null) {
            return [];
        }

        /** @var SchemaField|null $field */
        $field = $model->fields->firstWhere('id', $row->publishedField);
        $problem = $this->fieldProblem($row, $field);

        if ($field === null || $problem !== null) {
            return [(string) $problem];
        }

        return $this->stardust->describeModel($model->stardust_model_id)?->field($field->key)->isIndexed ?? false
            ? []
            : ["\"{$field->label}\" is still being indexed. Try again in a minute, once the background work has run."];
    }

    /**
     * Makes the model public, or changes how it is. Other models keep theirs.
     *
     * @throws InvalidPublicAccess
     */
    public function put(PublicModel $row): void
    {
        $problems = $this->problems($row);

        if ($problems !== []) {
            throw new InvalidPublicAccess($problems);
        }

        $this->change(function (array $rows) use ($row) {
            foreach ($rows as $position => $existing) {
                if ($existing->modelId === $row->modelId) {
                    $rows[$position] = $row;

                    return $rows;
                }
            }

            return [...$rows, $row];
        });
    }

    /**
     * Makes the model private. Other models keep theirs.
     */
    public function forget(int $modelId): void
    {
        $this->change(fn (array $rows) => array_filter($rows, fn (PublicModel $row) => $row->modelId !== $modelId));
    }

    /**
     * Why $field can't be what publishes the model's entries, or null when it
     * can.
     */
    private function fieldProblem(PublicModel $row, ?SchemaField $field): ?string
    {
        return match (true) {
            $field === null || $field->model_id !== $row->modelId => "The field that marks an entry as published wasn't found. Pick another, or none.",
            $field->type !== 'checkbox' => "\"{$field->label}\" isn't a checkbox. Pick a checkbox field, or none.",
            $field->required => "\"{$field->label}\" is required, so it is ticked on every entry and there could be no drafts. Pick another, or none.",
            ! $field->filterable => "Make \"{$field->label}\" filterable in the builder so unpublished entries can be left out.",
            default => null,
        };
    }

    /**
     * The saved rows, working or not, of the settings given or of the current
     * site's.
     *
     * @param  array<string, mixed>|null  $settings
     * @return list<PublicModel>
     */
    private function stored(?array $settings = null): array
    {
        $rows = ($settings ?? $this->site->get()->settings)['public_access']['models'] ?? [];

        return is_array($rows) ? array_map(PublicModel::fromArray(...), array_values(array_filter($rows, is_array(...)))) : [];
    }

    /**
     * Saves what $change makes of the rows as they are stored right now.
     *
     * @param  Closure(list<PublicModel>): array<int, PublicModel>  $change
     */
    private function change(Closure $change): void
    {
        $this->site->changeSettings(function (array $settings) use ($change) {
            $access = is_array($settings['public_access'] ?? null) ? $settings['public_access'] : [];
            $models = array_map(fn (PublicModel $row) => $row->toArray(), array_values($change($this->stored($settings))));

            return [...$settings, 'public_access' => [...$access, 'models' => $models]];
        });
    }
}
