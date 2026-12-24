<?php

namespace App\PublicAccess;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Sites\CurrentSite;
use App\StarDust\StarDustService;

/**
 * Which of the site's models anyone may read without signing in, kept in the
 * current site's settings under `public_access.models`. A model that isn't
 * listed is private.
 *
 * It sits in the settings, and not on each model, so copying or importing a
 * model never makes the copy public. A row whose model or published field has
 * since gone is left out when read, so that model is private again. Reading
 * it without its field would show every draft.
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
        $fields = $published === [] ? collect() : SchemaField::query()->whereIn('id', $published)->pluck('model_id', 'id');

        return array_values(array_filter($rows, fn (PublicModel $row) => $models->has($row->modelId)
            && ($row->publishedField === null || (int) $fields->get($row->publishedField) === $row->modelId)));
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

        if ($field === null) {
            return ["The field that marks an entry as published wasn't found. Pick another, or none."];
        }

        if ($field->type !== 'checkbox') {
            return ["\"{$field->label}\" isn't a checkbox. Pick a checkbox field, or none."];
        }

        if (! $field->filterable) {
            return ["Make \"{$field->label}\" filterable in the builder so unpublished entries can be left out."];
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

        $rows = $this->stored();

        foreach ($rows as $position => $existing) {
            if ($existing->modelId === $row->modelId) {
                $rows[$position] = $row;
                $this->store($rows);

                return;
            }
        }

        $this->store([...$rows, $row]);
    }

    /**
     * Makes the model private. Other models keep theirs.
     */
    public function forget(int $modelId): void
    {
        $this->store(array_filter($this->stored(), fn (PublicModel $row) => $row->modelId !== $modelId));
    }

    /**
     * The saved rows, working or not.
     *
     * @return list<PublicModel>
     */
    private function stored(): array
    {
        $rows = $this->site->get()->settings['public_access']['models'] ?? [];

        return is_array($rows) ? array_map(PublicModel::fromArray(...), array_values(array_filter($rows, is_array(...)))) : [];
    }

    /**
     * @param  array<int, PublicModel>  $rows
     */
    private function store(array $rows): void
    {
        $site = $this->site->get();
        $settings = $site->settings ?? [];
        $access = is_array($settings['public_access'] ?? null) ? $settings['public_access'] : [];
        $models = array_map(fn (PublicModel $row) => $row->toArray(), array_values($rows));

        $site->update(['settings' => [...$settings, 'public_access' => [...$access, 'models' => $models]]]);
    }
}
