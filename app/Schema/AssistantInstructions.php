<?php

namespace App\Schema;

use App\Schema\FieldTypes\FieldType;
use App\Schema\FieldTypes\Setting;
use App\Schema\FieldTypes\TypeCatalogue;
use Illuminate\Support\Str;

/**
 * The text a person copies into their own AI assistant, so that its answer
 * can be pasted back and imported. StarSystem sends nothing anywhere, and
 * the answer is checked like any imported file.
 */
class AssistantInstructions
{
    public function __construct(private readonly TypeCatalogue $types) {}

    public function text(): string
    {
        $withChoices = array_keys(array_filter(
            $this->types->offered(),
            fn (FieldType $type) => in_array('options_source', array_map(fn (Setting $setting) => $setting->input, $type->settings()), true),
        ));

        return implode("\n", [
            'Help me make a content model for StarSystem, a content management system. A model describes one kind of entry, such as Dish or Event, and has fields.',
            'If I haven\'t told you what I want to keep, ask me first.',
            'When you know, answer with one block of JSON and nothing else, in the same shape as the example at the end.',
            '',
            '- One entry is one item. A menu with dishes and prices needs a name and a price, not a list of dishes.',
            '- Use only the field types listed below, written as they are named before the colon.',
            '- Write "key" in English snake_case, starting with a letter, and use each key once. Write labels, help texts and choices in my language.',
            '- "slug" is the name of the model in addresses. Use lower-case letters, digits, hyphens or underscores, start with a letter, and use at most '.SchemaDiff::MAX_KEY_LENGTH.' characters.',
            '- Don\'t add "uuid" anywhere.',
            '- A link to another model can\'t be made this way, so leave it out. I\'ll add it myself.',
            '- Set "filterable" to true only for a field people will sort or search by, and only if its type has "can_filter".',
            '- Set "required" to true only when an entry makes no sense without the field. A required checkbox has to be ticked.',
            '- Set "shown_in_list" to true for three fields at most.',
            '- In "settings", list only what differs from the usual. Write numbers as numbers, and a list as a JSON list.',
            '- These types need their choices under "settings", written as in the example: '.implode(', ', $withChoices).'.',
            '- If the model holds pages of a website, add a required, filterable text field with the key "address" and a filterable checkbox with the key "published".',
            '',
            'The field types:',
            ...$this->typeLines(),
            '',
            'An example:',
            '```json',
            json_encode($this->example(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            '```',
            '',
            'What I want to keep:',
        ]);
    }

    /**
     * @return list<string>
     */
    private function typeLines(): array
    {
        $lines = [];

        foreach ($this->types->describe() as $key => $type) {
            $lines[] = "{$key}: ".json_encode($type, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return $lines;
    }

    /**
     * Made by the code that writes an export, so it can't drift from the
     * format an import reads.
     *
     * @return array<string, mixed>
     */
    private function example(): array
    {
        $field = fn (string $key, string $label, string $type, array $settings = [], bool $required = false, bool $filterable = false) => new FieldSpec(
            (string) Str::uuid(), $key, $label, $type, $settings, required: $required, filterable: $filterable, shownInList: true,
        );

        $schema = (new ModelSchema('dishes', 'Dishes', fields: [
            $field('name', 'Name', 'text', required: true, filterable: true),
            $field('course', 'Course', 'select', ['options' => OptionsSource::static([
                ['value' => 'starter', 'label' => 'Starter'],
                ['value' => 'main', 'label' => 'Main course'],
            ])], filterable: true),
            $field('vegetarian', 'Vegetarian', 'checkbox', filterable: true),
        ]))->toJson();

        $schema['fields'] = array_map(fn (array $field) => array_diff_key($field, ['uuid' => true, 'layout_slot' => true]), $schema['fields']);

        return $schema;
    }
}
