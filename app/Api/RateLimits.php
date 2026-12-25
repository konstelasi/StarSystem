<?php

namespace App\Api;

use Illuminate\Contracts\Cache\Repository;

/**
 * How often one caller may ask the content API in a minute. A key has a count
 * of its own, and callers without one are counted by network address.
 *
 * The counts live in the install's cache, which on shared hosting is a
 * database table, so nothing extra has to run on the host.
 */
final class RateLimits
{
    public function __construct(private readonly Repository $cache) {}

    /**
     * Counts one request.
     *
     * @return array{limit: int, remaining: int, retry_after: int, allowed: bool}
     */
    public function take(?int $keyId, string $ip): array
    {
        $limit = config()->integer($keyId === null ? 'starsystem.api.requests_without_key' : 'starsystem.api.requests_with_key');
        $counter = $keyId === null ? 'api-rate:ip:'.hash('xxh128', $this->network($ip)) : "api-rate:key:{$keyId}";
        $left = 60 - now()->getTimestamp() % 60;

        // One row per caller, started again each minute.
        $this->cache->add($counter, 0, $left);
        $count = (int) $this->cache->increment($counter);

        return [
            'limit' => $limit,
            'remaining' => max(0, $limit - $count),
            'retry_after' => $left,
            'allowed' => $count <= $limit,
        ];
    }

    /**
     * An IPv6 network counts as one address, since whoever has one has all the
     * addresses in it.
     */
    private function network(string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($ip);

        return $packed === false ? $ip : bin2hex(substr($packed, 0, 8));
    }
}
