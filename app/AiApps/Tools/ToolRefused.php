<?php

namespace App\AiApps\Tools;

use RuntimeException;

/**
 * A module's tool says no, with a sentence the app can act on, such as that no
 * product has the code it sent. It isn't a fault, so nothing notes it.
 */
final class ToolRefused extends RuntimeException
{
    /**
     * @param  string|null  $argument  The argument that was wrong, when one was.
     */
    public function __construct(string $message, public readonly ?string $argument = null)
    {
        parent::__construct($message);
    }
}
