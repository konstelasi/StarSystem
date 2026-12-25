<?php

namespace App\Schema\FieldTypes;

use App\Models\Module;
use App\Models\SchemaField;
use Illuminate\Support\Str;

/**
 * Which module each field needs whose type isn't there, because the module
 * that adds it is switched off or gone.
 */
final class MissingTypes
{
    public function __construct(private readonly FieldTypeRegistry $types) {}

    /**
     * The name of the module by field type. A type of no module isn't in it.
     *
     * @param  iterable<SchemaField>  $fields
     * @return array<string, string>
     */
    public function modules(iterable $fields): array
    {
        $slugs = [];

        foreach ($fields as $field) {
            if (! $this->types->has($field->type) && str_contains($field->type, '.')) {
                $slugs[$field->type] = Str::before($field->type, '.');
            }
        }

        if ($slugs === []) {
            return [];
        }

        // The name stays known while a module is off. One whose record is gone
        // goes by its slug.
        $names = Module::query()->whereIn('slug', $slugs)->pluck('name', 'slug');

        return array_map(fn (string $slug) => (string) ($names[$slug] ?? Str::headline($slug)), $slugs);
    }
}
