<?php

namespace App\AiApps\SignIn;

use RuntimeException;

/**
 * A mistake in the request of an app that is known and named an address of
 * its own, so the app can be told by sending the browser there.
 */
final class SendBack extends RuntimeException
{
    public function __construct(public readonly string $url, string $error)
    {
        parent::__construct($error);
    }
}
