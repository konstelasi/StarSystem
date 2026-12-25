<?php

namespace App\Ai;

use App\Net\UrlGuard;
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
    private readonly UrlGuard $guard;

    /**
     * @param  (Closure(string): list<string>)|null  $resolve  Host name to IP addresses.
     */
    public function __construct(?Closure $resolve = null)
    {
        $this->guard = new UrlGuard($resolve);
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

        if (! UrlGuard::isPlain($address) || ! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || array_intersect_key($parts, ['user' => 1, 'pass' => 1, 'query' => 1, 'fragment' => 1]) !== []) {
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
        $ips = $this->guard->addresses($host);

        if ($ips === []) {
            throw AiException::because("The address {$host} can't be found. Check it for a typing mistake.");
        }

        foreach ($ips as $ip) {
            if (! UrlGuard::isPublic($ip)) {
                throw AiException::because('This address belongs to a private or local network, which StarSystem doesn\'t connect to. Whoever runs the server can allow it with STARSYSTEM_AI_ALLOW_PRIVATE_ADDRESSES.');
            }
        }

        if (! $literal && extension_loaded('curl')) {
            $ip = str_contains($ips[0], ':') ? "[{$ips[0]}]" : $ips[0];
            $options['curl'] = [CURLOPT_RESOLVE => [$host.':'.($parts['port'] ?? 443).':'.$ip]];
        }

        return $options;
    }
}
