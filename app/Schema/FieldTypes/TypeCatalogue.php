<?php

namespace App\Schema\FieldTypes;

/**
 * The field types an AI may propose, and what it is told about each.
 */
class TypeCatalogue
{
    public function __construct(private readonly FieldTypeRegistry $types) {}

    /**
     * A link to another model is left to the person, because choosing that
     * model decides what others get to see.
     *
     * @return array<string, FieldType>
     */
    public function offered(): array
    {
        return array_filter(
            $this->types->all(),
            fn (FieldType $type) => ! in_array('model_link', array_map(fn (Setting $setting) => $setting->input, $type->settings()), true),
        );
    }

    /**
     * Each offered type by its key, with the settings an answer can fill.
     *
     * @return array<string, array{name: string, can_filter: bool, settings: object}>
     */
    public function describe(): array
    {
        return array_map(function (FieldType $type) {
            $settings = [];

            foreach ($type->settings() as $setting) {
                if (! in_array($setting->input, ['options_source', 'field'], true)) {
                    $settings[$setting->key] = trim("{$setting->label}. {$setting->help}").' '.match ($setting->input) {
                        'boolean' => 'true or false',
                        'number' => 'a number',
                        'select' => 'one of '.implode(', ', array_column($setting->choices ?? [], 'value')),
                        'string_list' => 'a list with commas between',
                        'choice_list' => 'a list, each one of '.implode(', ', array_column($setting->choices ?? [], 'value')),
                        default => 'text',
                    };
                }
            }

            return ['name' => $type->label(), 'can_filter' => $type->canFilter($type->resolveSettings([])), 'settings' => (object) $settings];
        }, $this->offered());
    }
}
