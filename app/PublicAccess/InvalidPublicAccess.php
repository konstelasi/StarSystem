<?php

namespace App\PublicAccess;

use RuntimeException;

/**
 * A model that can't be made public as asked. The problems are sentences for
 * the admin.
 */
final class InvalidPublicAccess extends RuntimeException
{
    /**
     * @param  non-empty-list<string>  $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', $problems));
    }
}
