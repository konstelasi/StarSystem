<?php

namespace App\Schema;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\Schema\FieldTypes\Core\RelationType;

/**
 * Carries the links between models across installs. A relation field keeps
 * ids, which mean nothing anywhere else, so an export file also names the
 * linked model by its slug and the label field by its key, and an import
 * turns the names back into the ids of the site it runs on.
 *
 * Only models the person may view entries of are named or found, so neither
 * direction tells them about one they can't see.
 */
final class PortableLinks
{
    public function __construct(private readonly SiteAccess $access) {}

    /**
     * The schema of $model with each link's names beside its ids.
     */
    public function named(ModelSchema $schema, SchemaModel $model, ?User $by): ModelSchema
    {
        return $schema->withFields(array_map(function (FieldSpec $field) use ($model, $by) {
            $link = $this->link($field);

            if ($link === null || $link['model'] === null) {
                return $field;
            }

            $target = $link['model'] === $model->id ? $model : $this->visible($by, 'id', $link['model']);
            $key = $target === null ? null : SchemaField::query()->where('model_id', $target->id)->whereKey($link['label_field'])->value('key');

            if ($key === null) {
                return $field;
            }

            return $this->pointedAt($field, [...$link, 'model_slug' => $target->slug, 'label_key' => $key]);
        }, $schema->fields));
    }

    /**
     * The schema of an export file with each link pointing at what this site
     * has. A link to the file's own model points at ModelSchema::SELF_ID,
     * since that model doesn't exist yet. A link that can't be followed is
     * listed with why, and its field is left as it was.
     *
     * @return array{schema: ModelSchema, missing: array<string, array{name: string, message: string}>}
     */
    public function resolve(ModelSchema $file, ?User $by): array
    {
        $fields = [];
        $missing = [];

        foreach ($file->fields as $field) {
            $link = $this->link($field);

            if ($link === null) {
                $fields[] = $field;

                continue;
            }

            $found = $this->find($field, $link, $file, $by);

            if (is_string($found)) {
                $missing[$field->uuid] = ['name' => trim($field->label) === '' ? $field->key : $field->label, 'message' => $found];
                $fields[] = $field;
            } else {
                $fields[] = $this->pointedAt($field, $found);
            }
        }

        return ['schema' => $file->withFields($fields), 'missing' => $missing];
    }

    /**
     * The target to use here, or the sentence that says why there is none.
     *
     * @param  array{model: ?int, label_field: ?string}  $link
     * @return array{model: ?int, label_field: ?string}|string
     */
    private function find(FieldSpec $field, array $link, ModelSchema $file, ?User $by): array|string
    {
        $written = $field->settings['target'];
        $slug = is_string($written['model_slug'] ?? null) ? $written['model_slug'] : '';
        $key = is_string($written['label_key'] ?? null) ? $written['label_key'] : '';
        $name = trim($field->label) === '' ? $field->key : $field->label;

        // A file from before links were named holds ids only. They still
        // work on the install that wrote it.
        if ($slug === '') {
            if ($link['label_field'] !== null && $file->field($link['label_field']) !== null) {
                return ['model' => ModelSchema::SELF_ID, 'label_field' => $link['label_field']];
            }

            if ($link['model'] === null) {
                return $link;
            }

            $target = $this->visible($by, 'id', $link['model']);
            $known = $target !== null && ($link['label_field'] === null
                || SchemaField::query()->where('model_id', $target->id)->whereKey($link['label_field'])->exists());

            return $known ? $link : SchemaException::text('":field" links to a model that this file names only by a number, and no model you can view matches it. Export the file again, or choose to leave such links out.', ['field' => $name]);
        }

        if ($slug === $file->slug) {
            $namer = $file->fieldByKey($key);

            return $namer !== null
                ? ['model' => ModelSchema::SELF_ID, 'label_field' => $namer->uuid]
                : SchemaException::text('":field" names entries by ":key", which the file has no field for.', ['field' => $name, 'key' => $key]);
        }

        $target = $this->visible($by, 'slug', $slug);

        // The same words for a model that isn't here and for one the person
        // can't view.
        if ($target === null) {
            return SchemaException::text('":field" links to the model ":slug", which isn\'t here or which your role can\'t view. Import that model first, or choose to leave such links out.', ['field' => $name, 'slug' => $slug]);
        }

        $uuid = SchemaField::query()->where('model_id', $target->id)->where('key', $key)->value('id');

        return $uuid !== null
            ? ['model' => $target->id, 'label_field' => (string) $uuid]
            : SchemaException::text('":field" names :model entries by ":key", and :model has no such field here. Add it there first, or choose to leave such links out.', ['field' => $name, 'model' => $target->label, 'key' => $key]);
    }

    /**
     * @return array{model: ?int, label_field: ?string}|null null for a field that isn't a relation
     */
    private function link(FieldSpec $field): ?array
    {
        if ($field->type !== 'relation' || ! is_array($field->settings['target'] ?? null)) {
            return null;
        }

        return RelationType::target($field->settings);
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private function pointedAt(FieldSpec $field, array $target): FieldSpec
    {
        return $field->with(['settings' => [...$field->settings, 'target' => $target]]);
    }

    private function visible(?User $by, string $column, int|string $value): ?SchemaModel
    {
        $model = SchemaModel::query()->where($column, $value)->where('status', SchemaModel::ACTIVE)->first();

        return $model !== null && ($by === null || $this->access->allows($by, Ability::ENTRIES_VIEW, $model->id)) ? $model : null;
    }
}
