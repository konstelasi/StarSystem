<?php

namespace App\AiApps\SignIn;

use App\AiApps\SiteAddress;

/**
 * One app asking to be let in, with everything about it checked that can be
 * checked before the person decides.
 */
final readonly class ConnectRequest
{
    private const LONGEST_STATE = 4096;

    private function __construct(
        public string $clientId,
        public string $appName,
        public string $redirectUri,
        public ?string $state,
        public string $challenge,
        public string $resource,
        public string $issuer,
    ) {}

    /**
     * Until the address to go back to is known to be the app's own, a mistake
     * is shown on the page. After that the app is told.
     *
     * @param  array<array-key, mixed>  $query
     *
     * @throws ConnectRefused
     * @throws SendBack
     */
    public static function read(array $query, ClientDocument $app, SiteAddress $site): self
    {
        $redirectUri = $query['redirect_uri'] ?? null;

        if (! is_string($redirectUri) || ! $app->allows($redirectUri)) {
            throw new ConnectRefused("This request asks to send you to an address that {$app->host()} doesn't list as its own, so nothing was sent anywhere.");
        }

        $state = $query['state'] ?? null;
        $state = is_string($state) && strlen($state) <= self::LONGEST_STATE ? $state : null;
        $refuse = fn (string $error, string $why) => new SendBack(self::address($redirectUri, [
            'error' => $error, 'error_description' => $why, 'state' => $state, 'iss' => $site->root,
        ]), $error);

        if ($state === null && isset($query['state'])) {
            throw $refuse('invalid_request', 'The state is too long or not a text.');
        }

        if (($query['response_type'] ?? null) !== 'code') {
            throw $refuse('unsupported_response_type', 'Only response_type=code is supported.');
        }

        $challenge = $query['code_challenge'] ?? null;

        if (! is_string($challenge) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge) !== 1 || ($query['code_challenge_method'] ?? null) !== 'S256') {
            throw $refuse('invalid_request', 'A code_challenge with the method S256 is needed.');
        }

        $resource = $query['resource'] ?? $site->endpoint();

        if (! is_string($resource) || ! $site->is($resource)) {
            throw $refuse('invalid_target', 'The resource has to be '.$site->endpoint().'.');
        }

        return new self($app->clientId, $app->name, $redirectUri, $state, $challenge, $resource, $site->root);
    }

    /**
     * What waits in the session while the person decides, so that nothing of
     * it goes through the form.
     *
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param  array<string, string|null>  $kept
     */
    public static function fromArray(array $kept): self
    {
        return new self(...$kept);
    }

    public function host(): string
    {
        return ClientDocument::hostOf($this->clientId);
    }

    public function withCode(string $code): string
    {
        return self::address($this->redirectUri, ['code' => $code, 'state' => $this->state, 'iss' => $this->issuer]);
    }

    public function denied(): string
    {
        return self::address($this->redirectUri, [
            'error' => 'access_denied', 'error_description' => 'The person did not connect the app.', 'state' => $this->state, 'iss' => $this->issuer,
        ]);
    }

    /**
     * @param  array<string, string|null>  $add
     */
    private static function address(string $redirectUri, array $add): string
    {
        return $redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').http_build_query($add, encoding_type: PHP_QUERY_RFC3986);
    }
}
