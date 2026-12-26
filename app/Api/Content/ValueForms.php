<?php

namespace App\Api\Content;

use App\Blocks\BlockList;
use App\Blocks\BlockTypeRegistry;
use App\Entries\HtmlCleaner;
use App\Models\SchemaField;
use App\Schema\FieldTypes\Core\RelationType;
use App\Schema\FieldTypes\FieldTypeRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Turns a stored value into the form the content API gives it, and back.
 *
 * A value StarDust has indexed comes back from the database as text, so what
 * a number or a checkbox holds is read by the field's type and never by how it
 * arrived. The same goes for a value stored under earlier settings of the
 * field, such as one id where a list is now allowed.
 */
final class ValueForms
{
    private const TEXT = ['text', 'textarea', 'email', 'url', 'code', 'hidden', 'radio'];

    public function __construct(
        private readonly FieldTypeRegistry $types,
        private readonly HtmlCleaner $cleaner,
        private readonly BlockTypeRegistry $blockTypes,
    ) {}

    /**
     * @param  array<int, string|null>  $labels  The names of linked entries, by id.
     * @param  array<string, array<string, mixed>>  $files  File details, by lowercase uuid.
     */
    public function out(SchemaField $field, mixed $stored, array $labels = [], array $files = []): mixed
    {
        $several = $this->several($field);

        return match (true) {
            $field->type === 'checkbox' => (int) (is_scalar($stored) ? $stored : 0) === 1,
            $field->type === 'relation' => $this->links(RelationType::ids($stored), $labels, $several),
            $field->type === 'file' => $this->files($stored, $files, $several),
            in_array($field->type, ['select', 'checkboxes'], true) && $several => self::texts($stored),
            in_array($field->type, self::TEXT, true), $field->type === 'select' => self::text($stored),
            $field->type === 'color' => ($color = self::text($stored)) === null ? null : strtolower($color),
            $field->type === 'rich_text' => ($html = self::text($stored)) === null ? null : $this->cleaner->clean($html),
            $field->type === 'number', $field->type === 'range' => is_numeric($stored) ? $stored + 0 : null,
            $field->type === 'datetime' => $this->time($stored, (bool) ($field->settings['date_only'] ?? false)),
            $field->type === 'blocks' => $this->blocksOut($stored, $files),
            // Whatever a module stores for a type of its own.
            default => $stored,
        };
    }

    /**
     * The value in the shape the admin's form sends, which the field type then
     * checks and stores.
     *
     * @return array{mixed, list<array{list<string|int>, string}>} The value, and what is wrong with it by the place in it.
     */
    public function in(SchemaField $field, mixed $sent): array
    {
        if ($sent === null || $sent === '') {
            return [$field->type === 'checkbox' ? false : null, []];
        }

        if ($field->type === 'blocks') {
            return $this->blocksIn($field, $sent);
        }

        if ($this->several($field)) {
            return match ($field->type) {
                'relation' => $this->each($field, $sent, self::linkedId(...), 'the id of an entry'),
                'file' => $this->each($field, $sent, self::fileId(...), 'the id of a file'),
                'select', 'checkboxes' => $this->each($field, $sent, self::string(...), 'text'),
                default => [$sent, []],
            };
        }

        [$read, $kind] = match ($field->type) {
            'checkbox' => [is_bool($sent) ? $sent : null, 'true or false'],
            'number', 'range' => [self::number($sent), 'a number'],
            'datetime' => ($field->settings['date_only'] ?? false)
                ? [Moment::isDay($sent) ? $sent : null, 'a date such as 2026-12-31']
                : [Moment::instant($sent)?->format('Y-m-d H:i:s'), 'a date and time with an offset, such as 2026-12-31T17:00:00+07:00'],
            'relation' => [self::linkedId($sent), 'the id of an entry'],
            'file' => [self::fileId($sent), 'the id of a file'],
            'color', 'rich_text', 'select' => [self::string($sent), 'text'],
            default => in_array($field->type, self::TEXT, true) ? [self::string($sent), 'text'] : [$sent, ''],
        };

        return $read === null ? [null, [[[], "{$field->label} must be {$kind}."]]] : [$read, []];
    }

    /**
     * A value to compare the field with, written as it is in a request except
     * that a query holds only text. Null when it can't be one.
     *
     * @return array{string|int|float|null, string} The value, and what it should be.
     */
    public function forFilter(SchemaField $field, mixed $value): array
    {
        if ((is_string($value) && $value === '') || ! is_scalar($value) || is_bool($value)) {
            return [null, 'one value'];
        }

        $type = $this->types->get($field->type);
        $settings = $type->resolveSettings($field->settings ?? []);
        $whole = filter_var($value, FILTER_VALIDATE_INT);

        return match (true) {
            $field->type === 'relation' => [is_int($whole) && $whole > 0 ? $whole : null, 'the id of an entry'],
            $field->type === 'datetime' && ($settings['date_only'] ?? false) => [Moment::isDay($value) ? "{$value}T00:00:00Z" : null, 'a date such as 2026-12-31'],
            $type->declaredType($settings) === 'datetime' => [Moment::instant($value) === null ? null : (string) $value, 'a date and time with an offset, such as 2026-12-31T10:00:00Z. A + is written %2B in an address'],
            $type->declaredType($settings) === 'int' => [is_int($whole) ? $whole : null, 'a whole number'],
            $type->declaredType($settings) === 'numeric' => [is_int($whole) ? $whole : (is_numeric($value) && is_finite((float) $value) ? (float) $value : null), 'a number'],
            default => [mb_strlen((string) $value) <= 4096 ? (string) $value : null, 'a text of at most 4096 characters'],
        };
    }

    public function several(SchemaField $field): bool
    {
        return $field->type === 'checkboxes'
            || (in_array($field->type, ['select', 'relation', 'file'], true) && (bool) ($field->settings['multiple'] ?? false));
    }

    /**
     * The file ids a stored value names, in lower case.
     *
     * @return list<string>
     */
    public static function fileIds(mixed $stored): array
    {
        return array_values(array_unique(array_map(strtolower(...), array_filter((array) $stored, fn ($id) => is_string($id) && $id !== ''))));
    }

    /**
     * What names a linked entry: the stored value of the field that was picked
     * for it, as text.
     */
    public function label(SchemaField $field, mixed $stored): ?string
    {
        $value = is_array($stored) || $field->type === 'relation' ? null : $this->out($field, $stored);
        $text = is_scalar($value) && ! is_bool($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }

    /**
     * Every value of a block is given as a field of its type is, so rich text
     * is cleaned. A block of a kind the site doesn't have gives no values.
     *
     * @param  array<string, array<string, mixed>>  $files
     * @return list<array{id: string, type: string, data: array<string, mixed>|null, hidden?: true}>
     */
    private function blocksOut(mixed $stored, array $files): array
    {
        return array_map(function (array $block) use ($files) {
            $type = $this->blockTypes->find($block['type']);
            $data = null;

            if ($type !== null) {
                $data = [];

                foreach ($type->fields() as $field) {
                    $data[$field->key] = $this->out($field->field(), $block['data'][$field->key] ?? null, files: $files);
                }
            }

            return ['id' => $block['id'], 'type' => $block['type'], 'data' => $data, ...(isset($block['hidden']) ? ['hidden' => true] : [])];
        }, BlockList::read($stored));
    }

    /**
     * Only the values are read here. Whether each item is a block the field
     * can take is asked by its rules, with those of the admin's form.
     *
     * @return array{mixed, list<array{list<string|int>, string}>}
     */
    private function blocksIn(SchemaField $field, mixed $sent): array
    {
        if (! is_array($sent) || ! array_is_list($sent)) {
            return [null, [[[], "{$field->label} must be a list."]]];
        }

        $wrong = [];

        foreach ($sent as $position => $block) {
            // A block without values is sent as {}, which ApiBody keeps as an object.
            if (is_array($block) && ($block['data'] ?? null) instanceof stdClass) {
                $block['data'] = $sent[$position]['data'] = (array) $block['data'];
            }

            $type = is_array($block) && is_string($block['type'] ?? null) ? $this->blockTypes->find($block['type']) : null;

            if ($type === null || ! is_array($block['data'] ?? null)) {
                continue;
            }

            foreach ($block['data'] as $key => $value) {
                $inside = $type->value((string) $key);

                if ($inside === null) {
                    $wrong[] = [[$position, 'data', (string) $key], "\"{$type->label()}\" has no value \"{$key}\"."];

                    continue;
                }

                [$read, $problems] = $this->in($inside->field(), $value);
                $sent[$position]['data'][$key] = $read;

                foreach ($problems as [$place, $message]) {
                    $wrong[] = [[$position, 'data', (string) $key, ...$place], $message];
                }
            }
        }

        return [$sent === [] ? null : $sent, $wrong];
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, string|null>  $labels
     * @return array{id: int, label: string|null}|list<array{id: int, label: string|null}>|null
     */
    private function links(array $ids, array $labels, bool $several): ?array
    {
        $links = array_map(fn (int $id) => ['id' => $id, 'label' => $labels[$id] ?? null], $ids);

        return $several ? $links : ($links[0] ?? null);
    }

    /**
     * A file that was deleted is left out of a list.
     *
     * @param  array<string, array<string, mixed>>  $files
     * @return array<array-key, mixed>|null
     */
    private function files(mixed $stored, array $files, bool $several): ?array
    {
        $found = array_values(array_filter(array_map(fn (string $id) => $files[$id] ?? null, self::fileIds($stored))));

        return $several ? $found : ($found[0] ?? null);
    }

    private function time(mixed $stored, bool $dateOnly): ?string
    {
        if (! is_string($stored) || $stored === '') {
            return null;
        }

        try {
            $time = CarbonImmutable::parse($stored, 'UTC')->utc();
        } catch (Throwable) {
            return null;
        }

        return $dateOnly ? $time->format('Y-m-d') : Moment::write($time);
    }

    private static function text(mixed $stored): ?string
    {
        // Several values left from when the field took a list.
        $stored = is_array($stored) ? ($stored[0] ?? null) : $stored;

        return is_scalar($stored) && (string) $stored !== '' ? (string) $stored : null;
    }

    /**
     * @return list<string>
     */
    private static function texts(mixed $stored): array
    {
        return array_values(array_map(strval(...), array_filter((array) $stored, fn ($item) => is_scalar($item) && (string) $item !== '')));
    }

    /**
     * @param  callable(mixed): (string|int|null)  $read
     * @return array{mixed, list<array{list<string|int>, string}>}
     */
    private function each(SchemaField $field, mixed $sent, callable $read, string $kind): array
    {
        if (! is_array($sent) || ! array_is_list($sent)) {
            return [null, [[[], "{$field->label} must be a list."]]];
        }

        $values = [];
        $wrong = [];

        foreach ($sent as $position => $item) {
            $value = $read($item);

            if ($value === null) {
                $wrong[] = [[$position], "Every value of {$field->label} must be {$kind}."];
            } else {
                $values[] = $value;
            }
        }

        // The admin's form sends nothing for an empty list.
        return [$values === [] ? null : $values, $wrong];
    }

    private static function string(mixed $sent): ?string
    {
        return is_string($sent) && $sent !== '' ? $sent : null;
    }

    private static function number(mixed $sent): int|float|null
    {
        return is_int($sent) || (is_float($sent) && is_finite($sent)) ? $sent : null;
    }

    private static function linkedId(mixed $sent): ?int
    {
        $id = is_array($sent) ? ($sent['id'] ?? null) : $sent;

        return is_int($id) && $id > 0 ? $id : null;
    }

    private static function fileId(mixed $sent): ?string
    {
        $id = is_array($sent) ? ($sent['id'] ?? null) : $sent;

        return is_string($id) && Str::isUuid($id) ? strtolower($id) : null;
    }
}
