<?php

namespace App\Schema\FieldTypes\Core;

use App\Blocks\BlockList;
use App\Blocks\BlocksRule;
use App\Blocks\BlockType;
use App\Blocks\BlockTypeRegistry;
use App\Schema\FieldTypes\FieldType;
use App\Schema\FieldTypes\Setting;

/**
 * A page made of blocks, stored as an ordered list. JSON-only.
 *
 * Its helpers are asked for when they are used, because the list of field
 * types holds this type and they need that list.
 */
class BlocksType extends FieldType
{
    public function key(): string
    {
        return 'blocks';
    }

    public function label(): string
    {
        return 'Blocks';
    }

    public function icon(): string
    {
        return 'blocks';
    }

    public function category(): string
    {
        return 'rich';
    }

    public function settings(): array
    {
        $types = array_map(fn (BlockType $type) => $type->label(), app(BlockTypeRegistry::class)->all());
        $times = array_count_values($types);

        // Two themes may each bring a price table, and the keys tell them apart.
        foreach ($types as $key => $label) {
            $types[$key] = $times[$label] > 1 ? "{$label} ({$key})" : $label;
        }

        return [
            Setting::choices('allowed', 'Blocks to offer', $types, 'Tick none to offer every kind.'),
            Setting::number('max', 'Block limit', BlocksRule::MOST_BLOCKS, rules: ['required', 'integer', 'min:1', 'max:100']),
        ];
    }

    public function storage(array $settings): array
    {
        return ['declaredType' => 'string', 'canFilter' => false];
    }

    public function rules(array $settings, bool $required): array
    {
        return ['' => ['bail', $required ? 'required' : 'nullable', 'array', 'list', new BlocksRule($settings)]];
    }

    public function normalize(mixed $value, array $settings = []): mixed
    {
        return app(BlockList::class)->normalize($value);
    }

    public function text(mixed $value, array $settings): string
    {
        return app(BlockList::class)->words($value);
    }
}
