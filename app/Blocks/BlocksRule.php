<?php

namespace App\Blocks;

use App\Schema\FieldTypes\FieldTypeRegistry;
use App\Schema\OptionsSource;
use App\Sites\CurrentSite;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Support\Facades\Validator as Validators;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * Whether a list of blocks can be saved. What is wrong with one block is said
 * at that block, or at the value in it, so the form can show it there.
 *
 * What the entry already holds isn't refused for a limit that came later, so a
 * lower number of blocks or a type taken off the list doesn't stop other edits.
 * Nor does a text from before the field was blocks, which had no size limit.
 */
final class BlocksRule implements ValidationRule, ValidatorAwareRule
{
    public const MOST_BLOCKS = 50;

    private const MOST_BYTES = 500_000;

    private Validator $validator;

    /**
     * @param  array<string, mixed>  $settings  The field's, with what the entry holds as `held`.
     */
    public function __construct(private readonly array $settings) {}

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // The rule for a list has said so.
        if (! is_array($value)) {
            return;
        }

        $held = BlockList::read($this->settings['held'] ?? null);
        $most = (int) ($this->settings['max'] ?? self::MOST_BLOCKS);

        if (count($value) > $most && count($value) > count($held)) {
            $fail("This page can hold at most {$most} ".($most === 1 ? 'block.' : 'blocks.'));

            return;
        }

        $bytes = self::bytes($value);

        if ($bytes > self::MOST_BYTES && $bytes > self::bytes($held)) {
            $fail('This page holds more than 500 KB of text. Move a part of it to another page.');

            return;
        }

        $held = array_column($held, null, 'id');

        foreach (array_values($value) as $position => $block) {
            $this->block("{$attribute}.{$position}", $position + 1, $block, $held);
        }
    }

    /**
     * @param  array<array-key, array{id: string, type: string, data: array<string, mixed>}>  $held  By id.
     */
    private function block(string $place, int $number, mixed $block, array $held): void
    {
        if (! is_array($block) || ! is_string($block['type'] ?? null) || $block['type'] === '' || ! is_array($block['data'] ?? null)) {
            $this->say($place, "Block {$number} isn't a block.");

            return;
        }

        if (array_key_exists('hidden', $block) && ! is_bool($block['hidden'])) {
            $this->say($place, "Block {$number} says neither yes nor no to being hidden. Send true or false.");
        }

        $id = is_string($block['id'] ?? null) ? $block['id'] : '';
        $before = $id === '' ? null : ($held[$id] ?? null);
        $before = ($before['type'] ?? null) === $block['type'] ? $before : null;
        $type = app(BlockTypeRegistry::class)->find($block['type']);

        // Only its module or theme knows how to check it, so it stays as it was.
        if ($type === null) {
            if ($before === null || self::comparable($block) !== self::comparable($before)) {
                $this->say($place, "Block {$number} is of a kind this site doesn't have, so it can't be added or changed.");
            }

            return;
        }

        $allowed = array_values(array_filter((array) ($this->settings['allowed'] ?? []), is_string(...)));

        if ($before === null && $allowed !== [] && ! in_array($type->key(), $allowed, true)) {
            $this->say($place, "Block {$number} ({$type->label()}) can't be used on this page.");

            return;
        }

        if ($before === null && ! app(BlockTypeRegistry::class)->isOffered($block['type'], app(CurrentSite::class)->get())) {
            $this->say($place, "Block {$number} ({$type->label()}) can't be used on this site.");

            return;
        }

        $this->values("{$place}.data", "in block {$number} ({$type->label()})", $type, $block['data'], $before['data'] ?? []);
    }

    /**
     * Each value is checked by the rules of its field type, as a field of a
     * model is.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>  $held
     */
    private function values(string $place, string $where, BlockType $type, array $data, array $held): void
    {
        $rules = [];
        $names = [];

        foreach ($type->fields() as $field) {
            $fieldType = app(FieldTypeRegistry::class)->get($field->type);
            $settings = $fieldType->resolveSettings($field->settings);

            if (isset($settings['options'])) {
                $settings['options'] = OptionsSource::withHeld($settings['options'], $held[$field->key] ?? null);
            }

            foreach ($fieldType->rules($settings, $field->required) as $suffix => $fieldRules) {
                $rules[$field->key.$suffix] = $fieldRules;
                $names[$field->key.$suffix] = "{$field->label} {$where}";
            }
        }

        $checked = Validators::make($data, $rules, $this->validator->customMessages, $names);

        foreach ($checked->errors()->messages() as $path => $messages) {
            $this->say("{$place}.{$path}", $messages[0]);
        }
    }

    /**
     * @param  array<array-key, mixed>  $blocks
     */
    private static function bytes(array $blocks): int
    {
        return strlen((string) json_encode($blocks, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function say(string $place, string $message): void
    {
        $this->validator->errors()->add($place, $message);
    }

    /**
     * A block in the form two copies are compared in. The form's own requests
     * have the spaces around a text cut off, so those don't count as a change.
     *
     * @param  array<array-key, mixed>  $block
     */
    private static function comparable(array $block): mixed
    {
        $trim = function (mixed $value) use (&$trim): mixed {
            return match (true) {
                is_array($value) => array_map($trim, $value),
                is_string($value) => Str::trim($value),
                default => $value,
            };
        };

        return BlockList::comparable($trim(['id' => $block['id'] ?? null, 'type' => $block['type'] ?? null, 'data' => $block['data'] ?? null]));
    }
}
