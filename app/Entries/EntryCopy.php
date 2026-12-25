<?php

namespace App\Entries;

use App\Blocks\BlockList;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Schema\FieldTypes\Core\TextType;
use Illuminate\Support\Arr;
use StarDust\Read\Entry;

/**
 * A new entry made from an existing one. The new entry form starts with the
 * original's values, and nothing is stored until the person saves it.
 */
final class EntryCopy
{
    private const SUFFIX = ' (copy)';

    /**
     * The values a copy starts with, by field key. An address is left empty,
     * so a new one is made, and the published box is off.
     *
     * @param  array<string, mixed>  $stored  The original's values.
     * @param  string|null  $publishedKey  The box that makes an entry of this model public.
     * @return array<string, mixed>
     */
    public static function values(SchemaModel $model, array $stored, ?string $publishedKey): array
    {
        $values = Arr::only($stored, $model->fields->pluck('key')->all());
        $addresses = self::addresses($model);

        foreach ($model->fields as $field) {
            if (in_array($field->key, $addresses, true)) {
                $values[$field->key] = null;
            } elseif ($field->type === 'checkbox' && ($field->key === $publishedKey || $field->key === 'published')) {
                // By its key too, so it is off on a model made public later.
                $values[$field->key] = false;
            }
        }

        // Marked as a copy, so its address differs from the original's.
        $title = self::title($model);
        $text = $title === null ? null : ($values[$title->key] ?? null);

        if (is_string($text) && $text !== '') {
            $most = $title->settings['max_length'] ?? null;

            if (mb_strlen($text.self::SUFFIX) <= (is_numeric($most) ? (int) $most : TextType::MAX_LENGTH)) {
                $values[$title->key] = $text.self::SUFFIX;
            }
        }

        return $values;
    }

    /**
     * The field that names an entry: the line of text its address is made
     * from, or else the first one.
     */
    public static function title(SchemaModel $model): ?SchemaField
    {
        $texts = $model->fields->where('type', 'text')->whereNotIn('key', self::addresses($model));
        $sources = $model->fields->where('type', 'text')
            ->map(fn (SchemaField $field) => TextType::fillFrom($field->settings))
            ->filter()
            ->all();

        return $texts->first(fn (SchemaField $field) => in_array($field->id, $sources, true)) ?? $texts->first();
    }

    /**
     * The original as the save of its copy counts it: what it holds is held
     * already, so a file in the trash, a link to a deleted entry or a block of
     * a kind that is gone doesn't stop the save.
     *
     * The form gave the blocks new ids, so the original's blocks are read
     * under those.
     *
     * @param  mixed  $blockIds  Field key => new block id => the original's.
     */
    public static function held(SchemaModel $model, Entry $original, mixed $blockIds): Entry
    {
        $fields = $original->fields;

        foreach ($model->fields->where('type', 'blocks') as $field) {
            $ids = is_array($blockIds) ? ($blockIds[$field->key] ?? null) : null;

            if (! is_array($ids) || ! array_key_exists($field->key, $fields)) {
                continue;
            }

            $renamed = array_flip(array_filter($ids, is_string(...)));
            $fields[$field->key] = array_map(
                fn (array $block) => [...$block, 'id' => (string) ($renamed[$block['id']] ?? $block['id'])],
                BlockList::read($fields[$field->key]),
            );
        }

        return new Entry($original->id, $original->tenantId, $original->modelId, $fields, $original->createdAt, null);
    }

    /**
     * The keys of the fields that hold an entry's address.
     *
     * @return list<string>
     */
    private static function addresses(SchemaModel $model): array
    {
        return array_values($model->fields
            ->filter(fn (SchemaField $field) => $field->key === 'slug'
                || ($field->type === 'text' && TextType::fillFrom($field->settings) !== null))
            ->map(fn (SchemaField $field) => $field->key)
            ->all());
    }
}
