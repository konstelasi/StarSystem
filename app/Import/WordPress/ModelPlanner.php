<?php

namespace App\Import\WordPress;

use App\Models\SchemaModel;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use Illuminate\Support\Str;

/**
 * Where each thing a WordPress post holds goes. A new model gets one field
 * for each. An existing one is mapped by hand, onto fields of a kind that
 * can hold the value.
 */
final class ModelPlanner
{
    /**
     * Each value with its label, the field type a new model gets, whether
     * that field is filterable, and the types of an existing field that can
     * take it.
     */
    public const SOURCES = [
        'title' => ['label' => 'Title', 'type' => 'text', 'filterable' => true, 'accepts' => ['text', 'textarea', 'hidden']],
        'slug' => ['label' => 'Address', 'type' => 'text', 'filterable' => true, 'accepts' => ['text', 'hidden']],
        'content' => ['label' => 'Content', 'type' => 'rich_text', 'filterable' => false, 'accepts' => ['rich_text', 'textarea', 'code', 'blocks']],
        'excerpt' => ['label' => 'Excerpt', 'type' => 'textarea', 'filterable' => false, 'accepts' => ['textarea', 'rich_text', 'text']],
        'date' => ['label' => 'Date', 'type' => 'datetime', 'filterable' => true, 'accepts' => ['datetime']],
        'published' => ['label' => 'Published', 'type' => 'checkbox', 'filterable' => true, 'accepts' => ['checkbox']],
        'author' => ['label' => 'Author', 'type' => 'text', 'filterable' => false, 'accepts' => ['text', 'textarea', 'hidden']],
        'categories' => ['label' => 'Categories', 'type' => 'text', 'filterable' => false, 'accepts' => ['text', 'textarea', 'checkboxes', 'select']],
        'tags' => ['label' => 'Tags', 'type' => 'text', 'filterable' => false, 'accepts' => ['text', 'textarea', 'checkboxes', 'select']],
        'featured_image' => ['label' => 'Featured image', 'type' => 'file', 'filterable' => false, 'accepts' => ['file']],
    ];

    public function __construct(private readonly SchemaManager $schema) {}

    public function create(string $slug, string $label, ?User $by): SaveResult
    {
        $fields = [];
        $title = (string) Str::uuid();

        foreach (self::SOURCES as $key => $source) {
            $fields[] = new FieldSpec(
                uuid: $key === 'title' ? $title : (string) Str::uuid(),
                key: $key,
                label: $source['label'],
                type: $source['type'],
                // For the entries written by hand after the import.
                settings: $key === 'slug' ? ['fill_from' => $title] : [],
                filterable: $source['filterable'],
                shownInList: in_array($key, ['title', 'date', 'published'], true),
            );
        }

        return $this->schema->createModel(new ModelSchema($slug, $label, fields: $fields), $by);
    }

    /**
     * The mapping of a model made by create().
     *
     * @return array<string, string> Source => field key.
     */
    public static function ownMapping(): array
    {
        return array_combine(array_keys(self::SOURCES), array_keys(self::SOURCES));
    }

    /**
     * What is wrong with a mapping onto an existing model, in sentences.
     *
     * @param  array<string, string>  $mapping  Source => field key.
     * @return list<string>
     */
    public static function problems(SchemaModel $model, array $mapping): array
    {
        $fields = $model->fields->keyBy('key');
        $problems = [];
        $used = [];

        foreach ($mapping as $source => $key) {
            $known = self::SOURCES[$source] ?? null;
            $field = $fields->get($key);

            if ($known === null || $field === null) {
                $problems[] = "{$model->label} has no field to take that value.";
            } elseif (! in_array($field->type, $known['accepts'], true)) {
                $problems[] = "The {$field->label} field of {$model->label} can't hold the {$known['label']}.";
            } elseif (isset($used[$key])) {
                $problems[] = "The {$field->label} field of {$model->label} was picked twice.";
            }

            $used[$key] = true;
        }

        if ($mapping === []) {
            $problems[] = "Pick at least one field of {$model->label} to fill.";
        }

        return $problems;
    }
}
