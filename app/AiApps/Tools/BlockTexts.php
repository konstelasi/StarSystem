<?php

namespace App\AiApps\Tools;

use App\Api\Refusal;
use App\Blocks\BlockList;
use App\Blocks\BlockTypeRegistry;
use App\Models\SchemaModel;

/**
 * The texts inside blocks fields. An app names one by its field, its block's
 * id and its value, such as "content.k3f9a2c1.title". A block is never named
 * by its place, because a person may have moved it in the meantime.
 *
 * The entry fields given here are written as the content API writes them.
 */
final class BlockTexts
{
    /** The key of a field holds no dot, so no such name is taken for one. */
    private const NAME = '/\A([^.]+)\.([a-z0-9]{8})\.([^.]+)\z/';

    public function __construct(
        private readonly BlockTypeRegistry $types,
        private readonly BlockList $blocks,
    ) {}

    /**
     * @return array{field: string, id: string, key: string}|null Null for any other name.
     */
    public static function split(string $name): ?array
    {
        return preg_match(self::NAME, $name, $part) === 1
            ? ['field' => $part[1], 'id' => $part[2], 'key' => $part[3]]
            : null;
    }

    /**
     * Every text of every blocks field, by its name. A block of a kind the
     * site doesn't have gives none.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, string>
     */
    public function flatten(SchemaModel $model, array $fields): array
    {
        $texts = [];

        foreach ($this->inModel($model) as $field) {
            foreach (BlockList::read($fields[$field] ?? null) as $block) {
                foreach ($this->types->find($block['type'])?->fields() ?? [] as $value) {
                    $text = $block['data'][$value->key] ?? null;
                    $name = "{$field}.{$block['id']}.{$value->key}";

                    if (in_array($value->type, BlockList::WORDS, true) && is_string($text) && self::split($name) !== null) {
                        $texts[$name] = $text;
                    }
                }
            }
        }

        return $texts;
    }

    /**
     * The text a name points at, or null when the value is empty.
     *
     * @param  array<string, mixed>  $fields
     * @param  string  $pointer  The argument that holds the name.
     *
     * @throws Refusal When the name points at no text.
     */
    public function find(SchemaModel $model, array $fields, string $name, string $pointer): ?string
    {
        ['field' => $field, 'id' => $id, 'key' => $key] = self::split($name) ?? ['field' => $name, 'id' => '', 'key' => ''];

        if (! in_array($field, $this->inModel($model), true)) {
            throw Refusal::malformed("\"{$field}\" holds no blocks.", $pointer);
        }

        $block = array_column(BlockList::read($fields[$field] ?? null), null, 'id')[$id]
            ?? throw Refusal::malformed("This entry has no block \"{$id}\" in \"{$field}\".", $pointer);

        $type = $this->types->find($block['type'])
            ?? throw Refusal::malformed("Block \"{$id}\" comes from a module or theme that isn't there, so its texts can't be read or changed.", $pointer);

        if (! in_array($type->value($key)?->type, BlockList::WORDS, true)) {
            throw Refusal::malformed("This {$type->label()} block has no text called \"{$key}\".", $pointer);
        }

        $text = $block['data'][$key] ?? null;

        return is_string($text) ? $text : null;
    }

    /**
     * The same list with one text replaced.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<array-key, mixed>
     */
    public function put(array $blocks, string $id, string $key, string $text): array
    {
        return array_map(
            fn (mixed $block) => is_array($block) && ($block['id'] ?? null) === $id
                ? [...$block, 'data' => [...(array) ($block['data'] ?? []), $key => $text]]
                : $block,
            $blocks,
        );
    }

    /**
     * The part of each text that fits in one answer, and where the rest
     * starts. A text in a block is cut like the text of a field, and stays in
     * its block. Everything else of a block counts toward the size and is
     * never cut.
     *
     * @param  array<string, mixed>  $fields
     * @return array{array<string, mixed>, array<string, array{length: int, next_from: int}>}
     */
    public function parts(SchemaModel $model, array $fields, int $from = 0): array
    {
        $texts = $this->flatten($model, $fields);
        $place = function (array $fields, string $name, string $text): array {
            $at = self::split($name);

            if ($at !== null) {
                $fields[$at['field']] = $this->put((array) $fields[$at['field']], $at['id'], $at['key'], $text);
            }

            return $fields;
        };

        foreach ($texts as $name => $text) {
            $fields = $place($fields, $name, '');
        }

        [$read, $cut] = Texts::parts([...$fields, ...$texts], $from);
        $fields = array_diff_key($read, $texts);

        foreach ($texts as $name => $text) {
            $fields = $place($fields, $name, (string) $read[$name]);
        }

        return [$fields, $cut];
    }

    /**
     * The name of a text of which the list sent for a field would lose a part:
     * one that read_entry cuts, and that is neither sent whole nor left out
     * together with its block.
     *
     * @param  array<string, mixed>  $fields  What the entry holds.
     */
    public function lost(SchemaModel $model, string $field, array $fields, mixed $sent): ?string
    {
        [, $cut] = $this->parts($model, $fields);
        $texts = $this->flatten($model, $fields);
        $blocks = BlockList::read(is_array($sent) ? $sent : null);

        foreach ($cut as $name => ['next_from' => $given]) {
            $asked = self::split($name);

            if ($asked === null || $asked['field'] !== $field) {
                continue;
            }

            foreach ($blocks as $block) {
                $short = $block['id'] === $asked['id'] && ($block['data'][$asked['key']] ?? null) !== $texts[$name];

                // Also the part itself under another id, or under none.
                if ($short || in_array(mb_substr($texts[$name], 0, $given), $block['data'], true)) {
                    return $name;
                }
            }
        }

        return null;
    }

    /**
     * A stored list in the shape the writer takes it, so that a change of one
     * text leaves every other value as it is. What the content API gives would
     * not do, since it leaves out a file that was deleted.
     *
     * @return list<array{id: string, type: string, data: array<string, mixed>}>
     */
    public function written(mixed $stored): array
    {
        return array_map(function (array $block) {
            $type = $this->types->find($block['type']);

            if ($type === null) {
                return $block;
            }

            $data = [];

            foreach ($type->fields() as $value) {
                $held = $block['data'][$value->key] ?? null;
                $data[$value->key] = $value->type === 'checkbox' && $held !== null ? (bool) $held : $held;
            }

            return [...$block, 'data' => $data];
        }, BlockList::read($stored));
    }

    /**
     * Each blocks field as one plain text, for a list of entries.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function inWords(SchemaModel $model, array $fields): array
    {
        foreach ($this->inModel($model) as $field) {
            if (array_key_exists($field, $fields)) {
                $fields[$field] = $this->blocks->words($fields[$field]);
            }
        }

        return $fields;
    }

    /**
     * The fields with only the values of each block, so that a search doesn't
     * find a block's id, the name of its type or the tags of a rich text.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function searchable(SchemaModel $model, array $fields): array
    {
        foreach ($this->inModel($model) as $field) {
            if (! array_key_exists($field, $fields)) {
                continue;
            }

            $fields[$field] = array_map(function (array $block) {
                $type = $this->types->find($block['type']);

                foreach ($block['data'] as $key => $value) {
                    if (is_string($value) && $type?->value((string) $key)?->type === 'rich_text') {
                        $block['data'][$key] = Texts::plain($value);
                    }
                }

                return array_values($block['data']);
            }, BlockList::read($fields[$field]));
        }

        return $fields;
    }

    /**
     * @return list<string> The names of the model's blocks fields.
     */
    private function inModel(SchemaModel $model): array
    {
        return array_values($model->fields->where('type', 'blocks')->pluck('key')->all());
    }
}
