<?php

namespace App\AiApps\Tools;

/**
 * Cuts texts so that an answer stays small enough for an app to read. All
 * lengths are in characters, and no character is ever split.
 */
final class Texts
{
    /** What one answer may hold, in characters of JSON. */
    public const MOST = 40000;

    /** How much of one field read_entry gives at once. */
    public const PART = 20000;

    /** What a list gives of each text, and what it falls back to when it is too long. */
    private const IN_A_LIST = [200, 100, 40, 0];

    /**
     * Shortens the texts of a list, without the formatting of a rich one.
     *
     * @param  list<array<string, mixed>>  $entries  As the content API writes them.
     * @param  list<string>  $rich  The names of the fields that hold HTML.
     * @return array{list<array<string, mixed>>, list<string>} The entries, and the names of the fields that lost something.
     */
    public static function list(array $entries, array $rich): array
    {
        foreach (self::IN_A_LIST as $most) {
            $cut = [];
            $short = array_map(function (array $entry) use ($most, $rich, &$cut) {
                $fields = (array) ($entry['fields'] ?? []);

                foreach ($fields as $name => $value) {
                    if (! is_string($value)) {
                        continue;
                    }

                    $text = in_array($name, $rich, true) ? self::plain($value) : $value;

                    if (mb_strlen($text) > $most) {
                        $text = mb_substr($text, 0, $most);
                        $cut[$name] = true;
                    }

                    $fields[$name] = $text;
                }

                return isset($entry['fields']) ? [...$entry, 'fields' => (object) $fields] : $entry;
            }, $entries);

            if (self::size($short) <= self::MOST) {
                return [$short, array_map(strval(...), array_keys($cut))];
            }
        }

        // Long even without any text, so only what every entry has is left.
        $names = array_unique(array_merge(...array_map(fn (array $entry) => array_keys((array) ($entry['fields'] ?? [])), $entries)));

        return [
            array_map(fn (array $entry) => [...$entry, 'fields' => (object) []], $entries),
            array_values(array_map(strval(...), $names)),
        ];
    }

    /**
     * The part of each text that fits, and where the rest starts.
     *
     * @param  array<string, mixed>  $fields
     * @return array{array<string, mixed>, array<string, array{length: int, next_from: int}>}
     */
    public static function parts(array $fields, int $from = 0): array
    {
        $whole = array_filter($fields, is_string(...));
        $lengths = array_map(mb_strlen(...), $whole);
        $shown = array_map(fn (int $length) => min(self::PART, max(0, $length - $from)), $lengths);
        $part = function (string $name) use ($whole, &$shown, $from) {
            return mb_substr($whole[$name], $from, $shown[$name]);
        };

        // Counted once without the texts and then text by text, since a page
        // of blocks can hold hundreds of them.
        $size = self::size(array_replace($fields, array_fill_keys(array_keys($whole), '')));

        foreach (array_keys($whole) as $name) {
            $size += self::size($part($name)) - 2;
        }

        // The longest gives way first, so a title isn't cut for a long body.
        while ($size > self::MOST - 2000 && $shown !== [] && max($shown) > 100) {
            $longest = array_keys($shown, max($shown), true)[0];
            $size -= self::size($part($longest));
            $shown[$longest] = intdiv($shown[$longest] * 3, 4);
            $size += self::size($part($longest));
        }

        $read = $fields;
        $cut = [];

        foreach (array_keys($whole) as $name) {
            $read[$name] = $part($name);
        }

        foreach ($lengths as $name => $length) {
            if ($from + $shown[$name] < $length) {
                $cut[$name] = ['length' => $length, 'next_from' => $from + $shown[$name]];
            }
        }

        return [$read, $cut];
    }

    /**
     * The words of an HTML text, with a space where a block or a line break
     * kept two apart.
     */
    public static function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags((string) preg_replace('/<(?=\/?(?:p|br|div|li|ul|ol|h[1-6]|td|th|tr|table|blockquote|pre|hr|figure|figcaption|section)\b)/i', ' <', $html)), ENT_QUOTES | ENT_HTML5);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function size(mixed $value): int
    {
        return mb_strlen((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
