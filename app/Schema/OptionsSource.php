<?php

namespace App\Schema;

/**
 * The list of choices of a choice field, stored as a plain array in the
 * field's settings so it round-trips through the export format unchanged:
 *
 *   {kind: 'static', options: [{value, label}]}
 *
 * A field saved by an earlier version may hold another kind, which took its
 * choices from a model or a module. It accepts any value until the model is
 * saved again, and that save asks for a typed list.
 */
final class OptionsSource
{
    /**
     * @return array{kind: 'static', options: list<array{value: string, label: string}>}
     */
    public static function empty(): array
    {
        return ['kind' => 'static', 'options' => []];
    }

    /**
     * @param  list<array{value: string, label: string}>  $options
     * @return array{kind: 'static', options: list<array{value: string, label: string}>}
     */
    public static function static(array $options): array
    {
        return ['kind' => 'static', 'options' => $options];
    }

    /**
     * The allowed values of a typed list, or null when the setting isn't one.
     *
     * @return list<string>|null
     */
    public static function staticValues(mixed $source): ?array
    {
        if (! is_array($source) || ($source['kind'] ?? null) !== 'static' || ! is_array($source['options'] ?? null)) {
            return null;
        }

        return array_values(array_map(fn ($option) => (string) ($option['value'] ?? ''), $source['options']));
    }

    /**
     * A typed list with the values an entry already holds added to it.
     */
    public static function withHeld(mixed $source, mixed $held): mixed
    {
        $allowed = self::staticValues($source);

        if ($allowed === null) {
            return $source;
        }

        foreach (is_array($held) ? $held : [$held] as $value) {
            if ((is_string($value) || is_int($value)) && ! in_array((string) $value, $allowed, true)) {
                $source['options'][] = ['value' => (string) $value, 'label' => (string) $value];
            }
        }

        return $source;
    }

    /**
     * @return list<string>
     */
    public static function errors(mixed $source): array
    {
        if (! is_array($source) || ($source['kind'] ?? null) !== 'static') {
            return ['Type the choices in as a list. They can no longer come from a model or a module, and entries keep what they hold.'];
        }

        return self::staticErrors($source['options'] ?? null);
    }

    /**
     * @return list<string>
     */
    private static function staticErrors(mixed $options): array
    {
        if (! is_array($options) || ! array_is_list($options)) {
            return ['The options must be a list.'];
        }

        $seen = [];
        foreach ($options as $option) {
            if (! is_array($option) || ! is_string($option['value'] ?? null) || ! is_string($option['label'] ?? null)
                || trim($option['value']) === '' || trim($option['label']) === '') {
                return ['Every choice needs a stored value and a label.'];
            }

            if (isset($seen[$option['value']])) {
                return ["The option value \"{$option['value']}\" is used twice."];
            }

            $seen[$option['value']] = true;
        }

        return [];
    }
}
