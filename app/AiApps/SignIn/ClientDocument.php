<?php

namespace App\AiApps\SignIn;

use Illuminate\Support\Str;

/**
 * Who an app says it is. An app names itself with an https address, its
 * client id, and at that address is a small document with its name and the
 * addresses a browser may be sent back to. Whoever controls the address is
 * the app, so the host name is what a person can trust and the name is not.
 */
final readonly class ClientDocument
{
    /** The characters an address may be written with. */
    private const ADDRESS = '/^[A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]+$/D';

    /**
     * @param  list<string>  $redirectUris
     */
    public function __construct(
        public string $clientId,
        public string $name,
        public array $redirectUris,
    ) {}

    /**
     * Whether a client id is an address the site will read.
     */
    public static function isClientId(string $clientId): bool
    {
        if (strlen($clientId) > 2048 || preg_match(self::ADDRESS, $clientId) !== 1) {
            return false;
        }

        $parts = parse_url($clientId);

        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || ($parts['path'] ?? '') === '') {
            return false;
        }

        return ! isset($parts['user']) && ! isset($parts['pass']) && ! str_contains($clientId, '#')
            && ($parts['port'] ?? 443) === 443
            && preg_match('/\/(\.|%2e){1,2}(\/|$)/i', $parts['path']) !== 1;
    }

    /**
     * @throws ConnectRefused when the document can't be accepted
     */
    public static function read(string $clientId, string $json): self
    {
        $document = json_decode($json, true, 16);

        if (! is_array($document) || ($document['client_id'] ?? null) !== $clientId) {
            throw new ConnectRefused('The document this app uses to say who it is names another address, so it can\'t be trusted.');
        }

        $methods = $document['token_endpoint_auth_methods_supported'] ?? null;
        $method = $document['token_endpoint_auth_method'] ?? null;

        if (! (is_array($methods) && in_array('none', $methods, true)) && $method !== 'none' && ! ($methods === null && $method === null)) {
            throw new ConnectRefused('This app wants to prove itself with a secret of its own, which a site can\'t check.');
        }

        $uris = is_array($document['redirect_uris'] ?? null) ? $document['redirect_uris'] : [];
        $uris = array_values(array_filter($uris, fn (mixed $uri) => is_string($uri) && self::mayReturnTo($uri)));

        if ($uris === []) {
            throw new ConnectRefused('This app doesn\'t say where you should be sent back to.');
        }

        $name = is_string($document['client_name'] ?? null) ? $document['client_name'] : '';

        // Without characters that are invisible or turn the text around.
        $name = Str::limit(Str::squish((string) preg_replace('/[\p{C}\p{Z}]+/u', ' ', $name)), 60, '');

        return new self($clientId, $name === '' ? self::hostOf($clientId) : $name, $uris);
    }

    /**
     * Whether the browser may be sent to this address, which has to be one of
     * the document's, letter for letter. A program on the person's own
     * computer picks a free port each time, so there the port may differ.
     */
    public function allows(string $redirectUri): bool
    {
        if (! self::mayReturnTo($redirectUri)) {
            return false;
        }

        if (in_array($redirectUri, $this->redirectUris, true)) {
            return true;
        }

        return self::isOnThisComputer($redirectUri)
            && in_array(self::withoutPort($redirectUri), array_map(self::withoutPort(...), array_filter($this->redirectUris, self::isOnThisComputer(...))), true);
    }

    public function host(): string
    {
        return self::hostOf($this->clientId);
    }

    public static function hostOf(string $address): string
    {
        return strtolower((string) parse_url($address, PHP_URL_HOST));
    }

    /**
     * Whether an address leads to a program on the person's own computer.
     */
    public static function isOnThisComputer(string $uri): bool
    {
        return preg_match('/^http:\/\/(localhost|127\.0\.0\.1|\[::1\])(:\d{1,5})?(\/|\?|$)/D', $uri) === 1;
    }

    private static function mayReturnTo(string $uri): bool
    {
        if (strlen($uri) > 2048 || preg_match(self::ADDRESS, $uri) !== 1 || str_contains($uri, '#')) {
            return false;
        }

        $parts = parse_url($uri);

        return $parts !== false && ($parts['host'] ?? '') !== '' && ! isset($parts['user']) && ! isset($parts['pass'])
            && (($parts['scheme'] ?? '') === 'https' || self::isOnThisComputer($uri));
    }

    private static function withoutPort(string $uri): string
    {
        return (string) preg_replace('/^(http:\/\/(?:localhost|127\.0\.0\.1|\[::1\])):\d{1,5}/', '$1', $uri);
    }
}
