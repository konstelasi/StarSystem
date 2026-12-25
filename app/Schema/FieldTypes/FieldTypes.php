<?php

namespace App\Schema\FieldTypes;

use App\Hooks\ExtensionPoint;
use InvalidArgumentException;
use Throwable;
use UnexpectedValueException;

/**
 * The field types modules add. A module lists each under "field_types" in its
 * module.json and adds its class from its provider, under the key the class
 * answers:
 *
 *     $this->app->make(FieldTypes::class)->add('events.date_range', DateRangeType::class);
 *
 * StarSystem's own types are registered in FieldTypeRegistry and don't come
 * through here.
 *
 * @extends ExtensionPoint<FieldType>
 */
final class FieldTypes extends ExtensionPoint
{
    protected function type(): string
    {
        return FieldType::class;
    }

    protected function point(): string
    {
        return 'field_types';
    }

    /**
     * A type is listed by name under "field_types", not under "points".
     */
    protected function allow(string $key): void
    {
        $owner = $this->owner();

        if ($owner === null) {
            return;
        }

        $prefix = "{$owner->slug}.";

        // A key without the slug is refused when it is stored, with a
        // sentence about that.
        if (str_starts_with($key, $prefix) && ! in_array(substr($key, strlen($prefix)), $owner->fieldTypes, true)) {
            throw new InvalidArgumentException("{$owner->name} adds the field type {$key}, which its module.json doesn't list under \"field_types\".");
        }
    }

    /**
     * The types that can be used, by key, each with the slug of its module.
     * One that is broken is left out and noted against its module, so its
     * fields behave as those of a module that is switched off.
     *
     * @return array<string, array{type: FieldType, module: ?string}>
     */
    public function types(): array
    {
        $types = [];

        foreach ($this->added() as $added) {
            try {
                $type = $this->build($added);

                if ($type->key() !== $added->key) {
                    throw new UnexpectedValueException("Its key() answers \"{$type->key()}\".");
                }

                if ($added->owner !== null && ($type->script() === null || $type->component() === null)) {
                    throw new UnexpectedValueException('It has to name a script and a component for the entry form.');
                }

                // Asked once here, so a type that throws never reaches a page.
                $type->toArray();

                $types[$added->key] = ['type' => $type, 'module' => $added->owner?->slug];
            } catch (Throwable $e) {
                $this->blame($added, "Its field type {$added->key} failed", $e);
            }
        }

        return $types;
    }
}
