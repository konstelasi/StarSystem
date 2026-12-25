<?php

namespace App\Schema\FieldTypes;

/**
 * Stands in for the type of a saved field whose module is switched off or
 * gone, so the rest of the model can still be changed. It keeps the settings
 * as they are, because only the module knows what they mean.
 */
final class MissingType extends FieldType
{
    public function __construct(private readonly string $key) {}

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return $this->key;
    }

    public function icon(): string
    {
        return 'puzzle';
    }

    public function category(): string
    {
        return 'advanced';
    }

    /**
     * How the value is really stored isn't known here. Nothing is done with
     * this answer, since a field that keeps its type is never converted.
     */
    public function storage(array $settings): array
    {
        return ['declaredType' => 'string', 'canFilter' => true];
    }

    public function resolveSettings(array $given): array
    {
        return $given;
    }
}
