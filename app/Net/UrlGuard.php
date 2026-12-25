<?php

namespace App\Net;

use Closure;

/**
 * Decides whether an address somebody else chose may be requested from this
 * server, so it can't be used to reach the host's own network.
 *
 * The caller connects to the IP returned here and nothing else, because a
 * second name lookup could answer differently. PinnedDownload does that.
 */
class UrlGuard
{
    /**
     * @param  (Closure(string): list<string>)|null  $resolve  The IPs of a host name.
     */
    public function __construct(private readonly ?Closure $resolve = null) {}

    /**
     * @param  list<string>|null  $hosts  The only hosts that may be asked, in lowercase. Any public one when null.
     * @return array{url: string, scheme: string, host: string, port: int, ip: string}
     *
     * @throws FetchRefused
     */
    public function check(string $url, bool $httpsOnly = true, ?array $hosts = null): array
    {
        if (! self::isPlain($url)) {
            throw new FetchRefused('The address has characters an address can\'t hold.');
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if ($host === '' || isset($parts['user']) || isset($parts['pass']) || ! in_array($scheme, $httpsOnly ? ['https'] : ['http', 'https'], true)) {
            throw new FetchRefused($httpsOnly
                ? 'Only a plain https address is fetched, with no user name or password in it.'
                : 'Only a plain http or https address is fetched, with no user name or password in it.');
        }

        if (preg_match('/^([a-z0-9._-]+|\[[0-9a-f:.]+\])$/D', $host) !== 1) {
            throw new FetchRefused('The host name in the address is not one that can be checked.');
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        if (! in_array($port, $httpsOnly ? [443] : [80, 443], true)) {
            throw new FetchRefused('Only the usual web port is used.');
        }

        if ($hosts !== null && ! in_array($host, $hosts, true)) {
            throw new FetchRefused("{$host} is not a place files may be fetched from.");
        }

        $ips = $this->addresses($host);

        if ($ips === []) {
            throw new FetchRefused("The name {$host} could not be looked up.");
        }

        // Every answer has to be public, or the connection could pick a private one.
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                throw new FetchRefused("{$host} points to a private or local address, so nothing was requested.");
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

    /**
     * Whether an address holds no space, control character or backslash, which
     * two readers of an address can take in two ways.
     */
    public static function isPlain(string $url): bool
    {
        return preg_match('/[\x00-\x20\\\\\x7F]/', $url) !== 1;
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
     * The IPs a host stands for, itself when it is one already, and none when
     * the name can't be looked up. Every one of them has to pass isPublic().
     *
     * @return list<string>
     */
    public function addresses(string $host): array
    {
        $bare = trim($host, '[]');

        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return [$bare];
        }

        if ($this->resolve !== null) {
            return ($this->resolve)($bare);
        }

        $ips = gethostbynamel($bare) ?: [];

        // Shared hosts sometimes disable this function.
        $records = function_exists('dns_get_record') ? @dns_get_record($bare, DNS_AAAA) : false;

        foreach ($records ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return $ips;
    }
}
