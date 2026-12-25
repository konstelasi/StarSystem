<?php

namespace App\Blocks;

use App\Schema\FieldTypes\FieldTypeRegistry;
use Illuminate\Support\Str;

/**
 * The value of a blocks field: an ordered list of blocks, each with an id, a
 * type and its values. A stored value is only read through read(), because it
 * may be the text of a field that was rich text before.
 *
 * A block whose type nothing defines is kept as it is. Its values are only
 * known to the module or theme that brought the type.
 *
 * A hidden block is kept but shown to nobody who only reads what is
 * published. Every such reader takes its list from visible(). The key is
 * there only when it is true.
 */
final class BlockList
{
    private const ID = '/\A[a-z0-9]{8}\z/';

    /** The field types whose values are words of the page. */
    public const WORDS = ['text', 'textarea', 'rich_text'];

    /** The most of the page's words a list of entries shows. */
    private const SUMMARY_LENGTH = 79;

    public function __construct(
        private readonly BlockTypeRegistry $types,
        private readonly FieldTypeRegistry $fieldTypes,
    ) {}

    /**
     * The blocks of a stored value, however it was stored.
     *
     * @return list<array{id: string, type: string, data: array<string, mixed>, hidden?: true}>
     */
    public static function read(mixed $stored): array
    {
        // Text from when the field was rich text is one text block.
        if (is_string($stored)) {
            return $stored === '' ? [] : [['id' => 'imported', 'type' => 'text', 'data' => ['body' => $stored]]];
        }

        $blocks = [];

        foreach (is_array($stored) ? $stored : [] as $block) {
            if (! is_array($block) || ! is_string($block['type'] ?? null) || $block['type'] === '') {
                continue;
            }

            $blocks[] = [
                'id' => is_string($block['id'] ?? null) ? $block['id'] : '',
                'type' => $block['type'],
                'data' => is_array($block['data'] ?? null) ? $block['data'] : [],
                ...(self::isHidden($block) ? ['hidden' => true] : []),
            ];
        }

        return $blocks;
    }

    /**
     * Anything that means yes hides, so an odd stored value doesn't put a
     * block online.
     *
     * @param  array<array-key, mixed>  $block
     */
    public static function isHidden(array $block): bool
    {
        return filter_var($block['hidden'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * A stored value without its hidden blocks. What isn't a list, such as the
     * text of a field that was rich text before, is handed back as it is.
     */
    public static function visible(mixed $stored): mixed
    {
        return is_array($stored)
            ? array_values(array_filter($stored, fn (mixed $block) => ! is_array($block) || ! self::isHidden($block)))
            : $stored;
    }

    /**
     * The list as it is stored. The values of a known type are in the order
     * the type lists them, so a database that returns keys in another order
     * doesn't make the same page look changed. A value the type doesn't list
     * stays after them, since an update or a module can drop one by mistake.
     *
     * @return list<array{id: string, type: string, data: array<string, mixed>, hidden?: true}>|null
     */
    public function normalize(mixed $value): ?array
    {
        $read = self::read($value);
        $blocks = [];
        $taken = [];
        $sent = [];

        // An id a block came with is never made for another one, or a link
        // to the first would lead to the second.
        foreach ($read as $block) {
            if (preg_match(self::ID, $block['id']) === 1) {
                $sent[$block['id']] = true;
            }
        }

        foreach ($read as $position => $block) {
            $type = $this->types->find($block['type']);
            $data = $type === null ? self::sorted($block['data']) : $this->values($type, $block['data']);
            $id = $block['id'];

            if (preg_match(self::ID, $id) !== 1 || isset($taken[$id])) {
                $id = self::madeId($position, $block['type'], $data, $taken + $sent);
            }

            $taken[$id] = true;
            $blocks[] = ['id' => $id, 'type' => $block['type'], 'data' => $data, ...(isset($block['hidden']) ? ['hidden' => true] : [])];
        }

        return $blocks === [] ? null : $blocks;
    }

    /**
     * Puts the stored values back into a block of an unknown type that was
     * sent without them, which is how the content API gives such a block.
     *
     * @param  array<array-key, mixed>  $sent
     * @return array<array-key, mixed>
     */
    public function keep(array $sent, mixed $stored): array
    {
        $held = array_column(self::read($stored), null, 'id');

        return array_map(function (mixed $block) use ($held) {
            if (! is_array($block) || ($block['data'] ?? null) !== null) {
                return $block;
            }

            $type = $block['type'] ?? null;
            $id = $block['id'] ?? null;

            if (is_string($type) && is_string($id) && $this->types->find($type) === null && ($held[$id]['type'] ?? null) === $type) {
                $block['data'] = $held[$id]['data'];
            }

            return $block;
        }, $sent);
    }

    /**
     * What a save may do with values nobody can see or check, which are those a
     * type doesn't list and all of a block whose type is gone. They stay as the
     * entry holds them, and nobody can add one.
     *
     * @param  list<array{id: string, type: string, data: array<string, mixed>, hidden?: true}>|null  $blocks  Normalized.
     * @return list<array{id: string, type: string, data: array<string, mixed>, hidden?: true}>|null
     */
    public function carry(?array $blocks, mixed $stored): ?array
    {
        if ($blocks === null) {
            return null;
        }

        $held = array_column(self::read($stored), null, 'id');

        return array_map(function (array $block) use ($held) {
            $type = $this->types->find($block['type']);
            $same = ($held[$block['id']]['type'] ?? null) === $block['type'];
            $before = $same ? $held[$block['id']]['data'] : [];

            // A block of a type that is gone can't be changed, and what a form
            // sends back has its spaces cut off, so the stored copy stays.
            if ($type === null) {
                return $same ? [...$block, 'data' => self::sorted($before)] : $block;
            }

            $listed = array_flip(array_map(fn (BlockField $field) => $field->key, $type->fields()));
            $block['data'] = array_intersect_key($block['data'], $listed) + (array) self::sorted(array_diff_key($before, $listed));

            return $block;
        }, $blocks);
    }

    /**
     * The files the blocks name, in lower case.
     *
     * @return list<string>
     */
    public function fileIds(mixed $stored): array
    {
        $ids = [];

        foreach (self::read($stored) as $block) {
            foreach ($this->types->find($block['type'])?->fields() ?? [] as $field) {
                if ($field->type !== 'file') {
                    continue;
                }

                foreach ((array) ($block['data'][$field->key] ?? null) as $id) {
                    if (is_string($id) && $id !== '') {
                        $ids[strtolower($id)] = true;
                    }
                }
            }
        }

        return array_map(strval(...), array_keys($ids));
    }

    /**
     * The words of the page, one entry for each value that holds some.
     *
     * @return list<array{id: string, type: string, key: string, rich: bool, text: string}>
     */
    public function texts(mixed $stored): array
    {
        $texts = [];

        foreach (self::read($stored) as $block) {
            foreach ($this->types->find($block['type'])?->fields() ?? [] as $field) {
                $text = $block['data'][$field->key] ?? null;

                if (in_array($field->type, self::WORDS, true) && is_string($text) && trim($text) !== '') {
                    $texts[] = ['id' => $block['id'], 'type' => $block['type'], 'key' => $field->key, 'rich' => $field->type === 'rich_text', 'text' => $text];
                }
            }
        }

        return $texts;
    }

    /**
     * Every word of the blocks a visitor gets, as plain text.
     */
    public function words(mixed $stored): string
    {
        $words = array_map(function (array $found) {
            $text = $found['text'];

            if ($found['rich']) {
                // Tags that end a word, so two paragraphs don't run into one.
                $spaced = preg_replace('~</?(?:p|div|li|ul|ol|h[1-6]|blockquote|pre|table|tr|t[dh]|figure|figcaption|br|hr)\b[^>]*>~i', ' ', $text) ?? '';
                $text = html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }

            return trim(preg_replace('/[\s\p{Z}]+/u', ' ', $text) ?? '');
        }, $this->texts(self::visible($stored)));

        return implode(' ', array_filter($words, fn (string $text) => $text !== ''));
    }

    /**
     * What a list of entries shows for the value: the first words of the page,
     * or how many blocks it has when none holds words. Null without a block.
     */
    public function summary(mixed $stored): ?string
    {
        $count = count(self::read($stored));

        if ($count === 0) {
            return null;
        }

        $words = $this->words($stored);

        if ($words === '') {
            return $count === 1 ? '1 block' : "{$count} blocks";
        }

        return Str::limit($words, self::SUMMARY_LENGTH, '…');
    }

    /**
     * The value with the keys of every object in it in one order. MySQL sorts
     * the keys of stored JSON its own way, so two copies are only compared
     * after this.
     */
    public static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::sorted(...), $value);

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    /**
     * A value in the form two copies of it are compared in. An empty text or
     * list is no value, a number is the same as its text, since it can come
     * back from the database as one, and the order of keys doesn't count.
     */
    public static function comparable(mixed $value): mixed
    {
        if (! is_array($value)) {
            return match (true) {
                $value === '' => null,
                is_int($value), is_float($value) => (string) $value,
                default => $value,
            };
        }

        $value = self::sorted(array_map(self::comparable(...), $value));

        // A value nobody filled in is the same as one the type didn't have yet.
        // In a list an empty item stays, because its place counts.
        if (! array_is_list($value)) {
            $value = array_filter($value, fn (mixed $item) => $item !== null);
        }

        return $value === [] ? null : $value;
    }

    /**
     * The declared values of a known type, each as its field type stores it,
     * and after them what the type doesn't declare, as it is.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(BlockType $type, array $data): array
    {
        $values = [];

        foreach ($type->fields() as $field) {
            $fieldType = $this->fieldTypes->get($field->type);
            $value = $fieldType->normalize($data[$field->key] ?? null, $fieldType->resolveSettings($field->settings));
            $values[$field->key] = $value === [] || $value === '' ? null : $value;
        }

        return $values + (array) self::sorted(array_diff_key($data, $values));
    }

    /**
     * An id worked out from the block itself, so normalizing the same list
     * twice gives the same ids.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, bool>  $taken
     */
    private static function madeId(int $position, string $type, array $data, array $taken): string
    {
        $from = "{$position}:{$type}:".json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
        $id = substr(hash('sha256', $from), 0, 8);

        for ($n = 1; isset($taken[$id]); $n++) {
            $id = substr(hash('sha256', "{$from}:{$n}"), 0, 8);
        }

        return $id;
    }
}
