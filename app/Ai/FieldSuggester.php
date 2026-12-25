<?php

namespace App\Ai;

use App\Schema\FieldSpec;
use App\Schema\FieldTypes\FieldType;
use App\Schema\FieldTypes\FieldTypeRegistry;
use App\Schema\FieldTypes\Setting;
use App\Schema\OptionsSource;
use App\Schema\SchemaDiff;
use Illuminate\Support\Str;

/**
 * Turns a description such as "a menu with dishes, prices and photos" into
 * proposed fields for the model builder.
 *
 * What comes back is checked against the field types this install has. A
 * part that doesn't fit is left out and named in a note, so the person knows
 * what to add by hand. Nothing is saved here.
 */
class FieldSuggester
{
    private const MOST_FIELDS = 40;

    public function __construct(
        private readonly Assistant $assistant,
        private readonly FieldTypeRegistry $types,
    ) {}

    /**
     * @param  list<string>  $existing  The labels of the fields the builder already shows.
     * @return array{fields: list<array<string, mixed>>, notes: list<string>, uncovered: list<string>}
     *
     * @throws AiException
     */
    public function suggest(string $modelLabel, string $description, array $existing): array
    {
        $offered = $this->offered();

        $answer = $this->assistant->ask(new Prompt($this->instructions($offered), [
            'model' => $modelLabel,
            'existing_fields' => $existing,
            'request' => $description,
        ], $this->schema(array_keys($offered))));

        $fields = [];
        $notes = [];
        $keys = [];

        $proposed = is_array($answer['fields'] ?? null) ? array_values($answer['fields']) : [];

        if (count($proposed) > self::MOST_FIELDS) {
            $notes[] = 'The answer had more than '.self::MOST_FIELDS.' fields. The rest were left out.';
            $proposed = array_slice($proposed, 0, self::MOST_FIELDS);
        }

        foreach ($proposed as $raw) {
            $field = is_array($raw) ? $this->field($raw, $offered, $keys, $notes) : null;

            if ($field !== null) {
                $keys[] = $field->key;
                $fields[] = $field->toJson();
            }
        }

        if ($fields === []) {
            throw AiException::because('No usable field came back. Describe what each entry should hold, such as "a name, a price and a photo".');
        }

        return ['fields' => $fields, 'notes' => $notes, 'uncovered' => $this->uncovered($answer['uncovered'] ?? null)];
    }

    /**
     * The types to propose. A link to another model is left to the person,
     * because choosing that model decides what others get to see.
     *
     * @return array<string, FieldType>
     */
    private function offered(): array
    {
        return array_filter(
            $this->types->all(),
            fn (FieldType $type) => ! in_array('model_link', array_map(fn (Setting $setting) => $setting->input, $type->settings()), true),
        );
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @param  array<string, FieldType>  $offered
     * @param  list<string>  $keys  Keys already taken in this answer.
     * @param  list<string>  $notes
     */
    private function field(array $raw, array $offered, array $keys, array &$notes): ?FieldSpec
    {
        $label = $this->line($raw['label'] ?? null, 120);

        if ($label === '') {
            $notes[] = 'A field without a name was left out.';

            return null;
        }

        $type = is_string($raw['type'] ?? null) ? ($offered[$raw['type']] ?? null) : null;

        if ($type === null) {
            $notes[] = "\"{$label}\" was left out, because it needs a kind of field that can't be proposed here.";

            return null;
        }

        $settings = $this->settings($type, $raw, $label, $notes);

        if ($type->settingErrors($settings) !== []) {
            $notes[] = "\"{$label}\" was left out, because its settings don't work together.";

            return null;
        }

        $helper = $this->line($raw['helper'] ?? null, 200);

        return new FieldSpec(
            uuid: (string) Str::uuid(),
            key: $this->key($raw['key'] ?? null, $label, $keys),
            label: $label,
            type: $type->key(),
            settings: $settings,
            helper: $helper === '' ? null : $helper,
            required: ($raw['required'] ?? null) === true,
            filterable: ($raw['filterable'] ?? null) === true && $type->canFilter($settings),
            shownInList: ($raw['shown_in_list'] ?? null) === true,
        );
    }

    /**
     * The type's defaults, with each proposed setting that is valid on top.
     *
     * @param  array<array-key, mixed>  $raw
     * @param  list<string>  $notes
     * @return array<string, mixed>
     */
    private function settings(FieldType $type, array $raw, string $label, array &$notes): array
    {
        $settings = $type->resolveSettings([]);
        $proposed = [];

        foreach (is_array($raw['settings'] ?? null) ? $raw['settings'] : [] as $pair) {
            if (is_array($pair) && is_string($pair['name'] ?? null) && is_scalar($pair['value'] ?? null)) {
                $proposed[$pair['name']] = $pair['value'];
            }
        }

        foreach ($type->settings() as $setting) {
            if ($setting->input === 'options_source') {
                $options = $this->options($raw['options'] ?? null);
                $settings[$setting->key] = OptionsSource::static($options);

                if ($options === []) {
                    $notes[] = "\"{$label}\" has no options yet. Add them in its settings.";
                }

                continue;
            }

            // Another field is named by an id the answer can't know.
            if ($setting->input === 'field' || ! array_key_exists($setting->key, $proposed)) {
                continue;
            }

            $value = $this->value($setting, $proposed[$setting->key]);

            // An empty value only means "leave this one alone".
            if ($value === null) {
                continue;
            }

            if ($type->settingErrors([...$settings, $setting->key => $value]) === []) {
                $settings[$setting->key] = $value;
            } else {
                $notes[] = "The setting \"{$setting->label}\" of \"{$label}\" wasn't valid, so it was left at its usual value.";
            }
        }

        return $settings;
    }

    private function value(Setting $setting, bool|int|float|string $value): mixed
    {
        $text = is_bool($value) ? ($value ? 'true' : 'false') : trim((string) $value);

        if ($text === '') {
            return null;
        }

        return match ($setting->input) {
            'boolean' => strtolower($text) === 'true',
            'number' => is_numeric($text) ? $text + 0 : $text,
            'string_list' => array_values(array_filter(array_map(trim(...), explode(',', $text)), fn (string $item) => $item !== '')),
            default => $text,
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function options(mixed $labels): array
    {
        $options = [];

        foreach (is_array($labels) ? array_slice($labels, 0, 100) : [] as $label) {
            $label = $this->line($label, 120);
            $value = Str::slug($label, '_') ?: $label;

            if ($label !== '') {
                $options[$value] ??= ['value' => $value, 'label' => $label];
            }
        }

        return array_values($options);
    }

    /**
     * @param  list<string>  $taken
     */
    private function key(mixed $proposed, string $label, array $taken): string
    {
        $key = is_string($proposed) && strlen($proposed) <= 64 && preg_match(SchemaDiff::KEY_PATTERN, $proposed) === 1
            ? $proposed
            : rtrim(substr(Str::slug($label, '_'), 0, 58), '_');

        if (preg_match(SchemaDiff::KEY_PATTERN, $key) !== 1) {
            $key = rtrim('field_'.$key, '_');
        }

        $unique = $key;

        for ($n = 2; in_array($unique, $taken, true); $n++) {
            $unique = "{$key}_{$n}";
        }

        return $unique;
    }

    /**
     * What the description asked for and no field covers, in the model's own
     * words. Shown as plain text.
     *
     * @return list<string>
     */
    private function uncovered(mixed $items): array
    {
        $lines = array_map(fn ($item) => $this->line($item, 200), is_array($items) ? array_slice($items, 0, 5) : []);

        return array_values(array_filter($lines, fn (string $line) => $line !== ''));
    }

    private function line(mixed $value, int $length): string
    {
        return is_string($value) ? trim(mb_substr(Str::squish($value), 0, $length)) : '';
    }

    /**
     * @param  array<string, FieldType>  $offered
     */
    private function instructions(array $offered): string
    {
        $types = array_map(function (FieldType $type) {
            $settings = [];

            foreach ($type->settings() as $setting) {
                if (! in_array($setting->input, ['options_source', 'field'], true)) {
                    $settings[$setting->key] = trim("{$setting->label}. {$setting->help}").' '.match ($setting->input) {
                        'boolean' => 'true or false',
                        'number' => 'a number',
                        'select' => 'one of '.implode(', ', array_column($setting->choices ?? [], 'value')),
                        'string_list' => 'a list with commas between',
                        default => 'text',
                    };
                }
            }

            return ['name' => $type->label(), 'can_filter' => $type->canFilter($type->resolveSettings([])), 'settings' => (object) $settings];
        }, $offered);

        return 'You help a person design a content model in a content management system. A model describes one kind of entry, such as Dish or Event, and has fields. '
            .'"request" describes in the person\'s own words what an entry should hold. Propose the fields it needs, in the order a person would fill them in, and no more than it needs. '
            ."Don't repeat anything in \"existing_fields\". One entry is one item, so \"a menu with dishes and prices\" needs a dish name and a price, and not a list of dishes.\n\n"
            .'Write labels, help texts and options in the language of the request. Keep "key" in English snake_case. Write a help text only where the label leaves a real question, and otherwise leave it empty. '
            .'Mark a field as required only when an entry makes no sense without it. Mark at most three fields to show in the list. Mark one as filterable only when people will sort or search by it. '
            .'Fill "options" only for a type that offers choices. List a setting only when it should differ from its usual value. '
            ."If something asked for fits none of the types, such as a link to another model, put it in \"uncovered\" as one short sentence instead of forcing it into a field.\n\n"
            .'The types are '.json_encode($types, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<string>  $types
     * @return array<string, mixed>
     */
    private function schema(array $types): array
    {
        $text = ['type' => 'string'];
        $flag = ['type' => 'boolean'];
        $texts = ['type' => 'array', 'items' => $text];

        return Prompt::object([
            'fields' => ['type' => 'array', 'items' => Prompt::object([
                'label' => $text,
                'key' => $text,
                'type' => ['type' => 'string', 'enum' => $types],
                'helper' => $text,
                'required' => $flag,
                'filterable' => $flag,
                'shown_in_list' => $flag,
                'options' => $texts,
                'settings' => ['type' => 'array', 'items' => Prompt::object(['name' => $text, 'value' => $text])],
            ])],
            'uncovered' => $texts,
        ]);
    }
}
