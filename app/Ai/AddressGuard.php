<?php

namespace App\Ai;

use Closure;

/**
 * Keeps a provider address typed by a person from reaching machines behind
 * the server's firewall, such as a database on 10.0.0.5 or a cloud host's
 * metadata service on 169.254.169.254.
 *
 * Every address the host name resolves to has to be public, and the request
 * is then tied to the one that was checked. Without that, a name could
 * resolve to a public address here and to a private one a moment later.
 */
class AddressGuard
{
    /** @var Closure(string): list<string> */
    private readonly Closure $resolve;

    /**
     * @param  (Closure(string): list<string>)|null  $resolve  Host name to IP addresses.
     */
    public function __construct(?Closure $resolve = null)
    {
        $this->resolve = $resolve ?? self::lookup(...);
    }

    /**
     * The address in the one form that is stored, without a trailing slash
     * or the path of the chat endpoint, which people often copy with it.
     */
    public static function normalize(string $address): string
    {
        $address = rtrim(trim($address), '/');

        return rtrim((string) preg_replace('#/chat/completions$#i', '', $address), '/');
    }

    /**
     * Checks the address and returns the HTTP client options that hold the
     * request to it.
     *
     * @return array<string, mixed>
     *
     * @throws AiException
     */
    public function check(string $address): array
    {
        $parts = parse_url($address);
        $private = config()->boolean('starsystem.ai.allow_private_addresses');

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || array_intersect_key($parts, ['user' => 1, 'pass' => 1, 'query' => 1, 'fragment' => 1]) !== []) {
            throw AiException::because('Enter a full address, such as https://api.example.com/v1, without a user name or a question mark.');
        }

        $scheme = strtolower($parts['scheme']);

        if ($scheme !== 'https' && ! ($private && $scheme === 'http')) {
            throw AiException::because('The address must start with https://, so the key and your content travel encrypted.');
        }

        // A redirect could lead anywhere, so none is followed.
        $options = ['allow_redirects' => false];

        if ($private) {
            return $options;
        }

        $host = trim($parts['host'], '[]');
        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $ips = $literal ? [$host] : ($this->resolve)($host);

        if ($ips === []) {
            throw AiException::because("The address {$host} can't be found. Check it for a typing mistake.");
        }

        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                throw AiException::because('This address belongs to a private or local network, which StarSystem doesn\'t connect to. Whoever runs the server can allow it with STARSYSTEM_AI_ALLOW_PRIVATE_ADDRESSES.');
            }
        }

        if (! $literal && extension_loaded('curl')) {
            $ip = str_contains($ips[0], ':') ? "[{$ips[0]}]" : $ips[0];
            $options['curl'] = [CURLOPT_RESOLVE => [$host.':'.($parts['port'] ?? 443).':'.$ip]];
        }

        return $options;
    }

    public static function isPublic(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        // IPv6 forms that carry an IPv4 address inside (mapped, NAT64, 6to4
        // and Teredo) could lead to a private one, so none is accepted. No
        // provider needs them.
        if (strlen($packed) === 16) {
            foreach (["\0\0\0\0\0\0\0\0\0\0", "\x00\x64\xff\x9b", "\x20\x02", "\x20\x01\x00\x00"] as $prefix) {
                if (str_starts_with($packed, $prefix)) {
                    return false;
                }
            }

            // Multicast.
            if ($packed[0] === "\xff") {
                return false;
            }
        } elseif (ord($packed[0]) >= 224) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /**
     * @return list<string>
     */
    private static function lookup(string $host): array
    {
        $v4 = gethostbynamel($host);

        if ($v4 !== false && $v4 !== []) {
            return array_values($v4);
        }

        // Shared hosts sometimes disable this function.
        $records = function_exists('dns_get_record') ? @dns_get_record($host, DNS_AAAA) : false;

        return array_values(array_filter(array_column($records ?: [], 'ipv6'), is_string(...)));
    }
}
