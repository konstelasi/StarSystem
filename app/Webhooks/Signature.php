<?php

namespace App\Webhooks;

/**
 * What lets a service tell that a call is genuine. It covers the time as well
 * as the body, so a copied call can be refused when it is old.
 */
final class Signature
{
    public static function header(string $body, string $secret, int $time): string
    {
        return "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret);
    }
}
