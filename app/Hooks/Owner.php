<?php

namespace App\Hooks;

/**
 * The module that is loading, with what its module.json says it adds.
 */
final class Owner
{
    /**
     * @param  list<string>  $points  The extension points it attaches to.
     * @param  list<string>  $fieldTypes  The short names of its field types.
     * @param  list<string>  $tools  The short names of its tools for AI apps.
     */
    public function __construct(
        public readonly string $slug,
        public readonly string $name,
        public readonly array $points = [],
        public readonly array $fieldTypes = [],
        public readonly array $tools = [],
    ) {}
}
