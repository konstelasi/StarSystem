<?php

namespace App\Sites;

/**
 * A domain as a site lists it: the host name alone, in lower case, with no
 * scheme, port or path, the same shape a request's host has.
 */
final class DomainName
{
    private const LABEL = '[a-z0-9]([a-z0-9_-]{0,61}[a-z0-9])?';

    /**
     * The domain as it is stored, or null when what was typed is more, or
     * other, than a host name.
     */
    public static function normalise(string $typed): ?string
    {
        // A trailing dot names the same host.
        $domain = rtrim(strtolower(trim($typed)), '.');

        $valid = strlen($domain) <= 253
            && preg_match('/\A'.self::LABEL.'(\.'.self::LABEL.')*\z/', $domain) === 1;

        return $valid ? $domain : null;
    }
}
