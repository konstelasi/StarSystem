<?php

namespace Modules\Example;

use App\Schema\FieldTypes\FieldType;

/**
 * A rating from 1 to 5, stored as text.
 */
class RatingType extends FieldType
{
    public function key(): string
    {
        return 'example.rating';
    }

    public function label(): string
    {
        return 'Rating (example)';
    }

    public function icon(): string
    {
        return 'star';
    }

    public function category(): string
    {
        return 'number';
    }

    public function storage(array $settings): array
    {
        return ['declaredType' => 'string', 'canFilter' => false];
    }

    public function script(): string
    {
        return 'components.js';
    }

    public function component(): string
    {
        return 'RatingInput';
    }

    public function text(mixed $value, array $settings): string
    {
        return "{$value} of 5";
    }

    protected function valueRules(array $settings): array
    {
        return ['integer', 'between:1,5'];
    }
}
