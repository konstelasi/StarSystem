<?php

namespace App\Hooks;

/**
 * One class or object attached to an extension point.
 */
final class Added
{
    /**
     * @param  Owner|null  $owner  Null when StarSystem added it.
     */
    public function __construct(
        public readonly string $key,
        public readonly ?Owner $owner,
        public readonly object|string $extension,
        public readonly int $order,
    ) {}
}
