<?php

namespace App\Entries;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Schema\FieldTypes\Core\TextType;
use Normalizer;

/**
 * Fills in the text fields of a new entry that take their value from another
 * one, such as the address of a post from its title. Every way of creating an
 * entry calls this before the values are checked, so a required address may
 * be left out.
 *
 * resources/js/lib/address.ts writes the same address while a person types.
 */
final class AddressFill
{
    /** The longest address made, in characters. */
    public const MOST = 120;

    /** Letters that aren't a plain letter with a mark on it. */
    private const LETTERS = [
        'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'þ' => 'th', 'ø' => 'o', 'đ' => 'd',
        'ð' => 'd', 'ł' => 'l', 'ħ' => 'h', 'ı' => 'i', "'" => '', '’' => '', 'ʼ' => '',
    ];

    /**
     * @param  array<string, mixed>  $values  The values of a new entry, by field key.
     * @return array<string, mixed>
     */
    public static function fill(SchemaModel $model, array $values): array
    {
        // Again after a change, since a field can take from a filled one.
        do {
            $before = $values;

            foreach ($model->fields->where('type', 'text') as $field) {
                $address = self::for($model, $field, $values);

                if ($address !== '' && in_array($values[$field->key] ?? null, [null, ''], true)) {
                    $values[$field->key] = $address;
                }
            }
        } while ($values !== $before);

        return $values;
    }

    /**
     * The text in the form of an address: lowercase letters without accents,
     * digits and single hyphens. Empty when nothing in it can be written so.
     */
    public static function address(string $text, int $most = self::MOST): string
    {
        $text = (string) preg_replace('/\p{M}/u', '', (string) Normalizer::normalize($text, Normalizer::FORM_KD));
        $text = strtr(mb_strtolower($text), self::LETTERS);
        $address = trim((string) preg_replace('/[^a-z0-9]+/', '-', $text), '-');

        if (strlen($address) <= $most) {
            return $address;
        }

        $cut = substr($address, 0, $most);

        // Back to the end of the last whole word, unless it is all one word.
        if ($address[$most] !== '-' && str_contains($cut, '-')) {
            $cut = substr($cut, 0, (int) strrpos($cut, '-'));
        }

        return rtrim($cut, '-');
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function for(SchemaModel $model, SchemaField $field, array $values): string
    {
        $from = TextType::fillFrom($field->settings);
        $source = $from === null ? null : $model->fields->firstWhere('id', $from);
        $text = $source === null ? null : ($values[$source->key] ?? null);
        $most = $field->settings['max_length'] ?? null;

        return is_string($text) ? self::address($text, is_numeric($most) ? min((int) $most, self::MOST) : self::MOST) : '';
    }
}
