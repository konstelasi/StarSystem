<?php

namespace App\Import\WordPress;

use Closure;

/**
 * Decides whether an address taken from an uploaded file may be requested
 * from this server, so a crafted export can't reach the host's own network.
 *
 * The caller connects to the IP returned here and nothing else, because a
 * second name lookup could answer differently.
 */
class UrlGuard
{
    /**
     * @param  (Closure(string): list<string>)|null  $resolve  The IPs of a host name.
     */
    public function __construct(private readonly ?Closure $resolve = null) {}

    /**
     * @param  list<string>  $hosts  The hosts that may be asked, in lowercase.
     * @return array{url: string, scheme: string, host: string, port: int, ip: string}
     *
     * @throws MediaRefused
     */
    public function check(string $url, array $hosts): array
    {
        if (preg_match('/[\x00-\x20\\\\\x7F]/', $url)) {
            throw new MediaRefused('The address has characters an address can\'t hold.');
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new MediaRefused('Only plain http and https addresses are fetched.');
        }

        if (! preg_match('/^([a-z0-9._-]+|\[[0-9a-f:.]+\])$/', $host)) {
            throw new MediaRefused('The host name in the address is not one that can be checked.');
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        if (! in_array($port, [80, 443], true)) {
            throw new MediaRefused('Only the usual web ports are used.');
        }

        if (! in_array($host, $hosts, true)) {
            throw new MediaRefused("{$host} was not ticked as a place to copy files from.");
        }

        $bare = trim($host, '[]');
        $ips = filter_var($bare, FILTER_VALIDATE_IP) ? [$bare] : $this->lookup($bare);

        if ($ips === []) {
            throw new MediaRefused("The name {$host} could not be looked up.");
        }

        // Every answer has to be public, or the connection could pick a private one.
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                throw new MediaRefused("{$host} points to a private or local address, so nothing was requested.");
            }
        }

        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return [
            'url' => "{$scheme}://{$host}:{$port}{$path}{$query}",
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'ip' => $ips[0],
        ];
    }

    public static function isPublic(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }

        $bytes = (string) inet_pton($ip);

        if (strlen($bytes) === 4) {
            // Multicast.
            return ord($bytes[0]) < 224;
        }

        // Only global unicast, 2000::/3, less the ranges that carry an IPv4
        // address inside, which could be a private one.
        return (ord($bytes[0]) & 0xE0) === 0x20 && ! str_starts_with($bytes, "\x20\x02") && ! str_starts_with($bytes, "\x20\x01\x00\x00");
    }

    /**
     * @return list<string>
     */
    private function lookup(string $host): array
    {
        if ($this->resolve !== null) {
            return ($this->resolve)($host);
        }

        $ips = gethostbynamel($host) ?: [];

        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values($ips);
    }
}
