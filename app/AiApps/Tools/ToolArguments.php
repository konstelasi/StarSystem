<?php

namespace App\AiApps\Tools;

use App\Api\Http\ApiBody;
use App\Api\Refusal;
use stdClass;

/**
 * Checks what an app sent to a tool against the schema the app was shown, and
 * says what is wrong in words its language model can act on. It knows the
 * parts of JSON Schema that our tools use and no others.
 */
final class ToolArguments
{
    /**
     * @return array<string, mixed> The arguments by name, objects inside them as arrays.
     *
     * @throws Refusal
     */
    public static function read(stdClass $schema, stdClass $sent): array
    {
        self::object($schema, $sent, []);
        $read = [];

        foreach (get_object_vars($sent) as $name => $value) {
            $read[$name] = ApiBody::plain($value);
        }

        return $read;
    }

    /**
     * Which argument a wrong place in the arguments is in, as a pointer.
     */
    public static function at(string|int ...$place): string
    {
        return Refusal::at('arguments', ...$place);
    }

    /**
     * @param  list<string|int>  $place
     */
    private static function object(stdClass $schema, stdClass $sent, array $place): void
    {
        $known = get_object_vars($schema->properties ?? new stdClass);

        foreach ($schema->required ?? [] as $name) {
            if (! property_exists($sent, $name)) {
                throw self::wrong([...$place, $name], "\"{$name}\" is missing.");
            }
        }

        foreach (get_object_vars($sent) as $name => $value) {
            if (isset($known[$name])) {
                $sent->{$name} = self::value($known[$name], $value, [...$place, $name]);
            } elseif (($schema->additionalProperties ?? true) === false) {
                throw self::wrong([...$place, $name], "\"{$name}\" is not an argument here. The arguments are ".implode(', ', array_keys($known)).'.');
            }
        }
    }

    /**
     * @param  list<string|int>  $place
     */
    private static function value(stdClass $schema, mixed $value, array $place): mixed
    {
        $name = end($place);
        $name = is_int($name) ? $place[count($place) - 2].' '.($name + 1) : $name;
        $refuse = fn (string $what) => self::wrong($place, "\"{$name}\" has to be {$what}.");

        switch ($schema->type ?? null) {
            case 'object':
                $value instanceof stdClass || throw $refuse('an object');
                self::object($schema, $value, $place);
                break;

            case 'array':
                is_array($value) || throw $refuse('a list');
                count($value) >= ($schema->minItems ?? 0) || throw $refuse("a list of at least {$schema->minItems}");
                count($value) <= ($schema->maxItems ?? PHP_INT_MAX) || throw $refuse("a list of at most {$schema->maxItems}");

                foreach ($value as $n => $item) {
                    $value[$n] = self::value($schema->items, $item, [...$place, $n]);
                }
                break;

            case 'string':
                is_string($value) || throw $refuse('a text');
                mb_strlen($value) >= ($schema->minLength ?? 0) || throw $refuse("at least {$schema->minLength} characters long");
                mb_strlen($value) <= ($schema->maxLength ?? PHP_INT_MAX) || throw $refuse("at most {$schema->maxLength} characters long");
                break;

            case 'integer':
                // 3.0 is a whole number in JSON.
                $value = is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX ? (int) $value : $value;
                is_int($value) || throw $refuse('a whole number');
                $value >= ($schema->minimum ?? PHP_INT_MIN) || throw $refuse("at least {$schema->minimum}");
                $value <= ($schema->maximum ?? PHP_INT_MAX) || throw $refuse("at most {$schema->maximum}");
                break;

            case 'boolean':
                is_bool($value) || throw $refuse('true or false');
                break;
        }

        if (isset($schema->enum) && ! in_array($value, $schema->enum, true)) {
            throw $refuse('one of '.implode(', ', $schema->enum));
        }

        return $value;
    }

    /**
     * @param  list<string|int>  $place
     */
    private static function wrong(array $place, string $message): Refusal
    {
        return Refusal::malformed($message, self::at(...$place));
    }
}
