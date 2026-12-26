<?php

namespace App\Api\Http;

use App\Api\ApiCaller;
use App\Api\ApiKeyRejected;
use App\Api\ApiKeys;
use App\Api\RateLimits;
use App\Api\Refusal;
use App\Preview\PreviewPasses;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use Closure;
use Illuminate\Http\Request;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds out who is asking the content API. A key arrives as
 * `Authorization: Bearer ssk_...`. A request without one, or with the header
 * of another scheme such as a password on the web server, has no key. A key
 * that doesn't work is refused.
 *
 * A preview token arrives in a header of its own, `X-StarSystem-Preview`, and
 * never together with a key.
 *
 * Each request is counted here too, a key under its own name and anybody else
 * under the network address. A key that doesn't work counts as anybody.
 *
 * Needs the site resolved first, since a key belongs to one site.
 */
class IdentifyApiCaller
{
    public function __construct(
        private readonly ApiKeys $keys,
        private readonly PublicAccess $public,
        private readonly RateLimits $limits,
        private readonly PreviewPasses $passes,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Both are taken off before anything here can fail.
        $preview = $this->takePreviewToken($request);
        $token = $this->takeToken($request);

        $request->attributes->set(ApiCaller::class, $preview === null
            ? $this->caller($request, $token)
            : $this->previewing($request, $preview, $token !== null));

        return $next($request);
    }

    private function caller(Request $request, #[SensitiveParameter] ?string $token): ApiCaller
    {
        try {
            $key = $token === null ? null : $this->keys->authenticate($token, (string) $request->ip());
        } catch (ApiKeyRejected $e) {
            $this->count($request, null);

            throw $e;
        }

        $this->count($request, $key?->id);

        return $key === null ? ApiCaller::withoutKey($this->publicModelIds()) : ApiCaller::withKey($key);
    }

    /**
     * Counted under the network address, as anybody without a key is.
     */
    private function previewing(Request $request, #[SensitiveParameter] string $preview, bool $withKey): ApiCaller
    {
        $this->count($request, null);

        if ($withKey) {
            throw Refusal::malformed('Send a key or a preview token, not both.', '/header/X-StarSystem-Preview');
        }

        $entry = $this->passes->read($preview);

        return ApiCaller::previewing($this->publicModelIds(), $entry);
    }

    /**
     * The preview token the request carries, taken off it as a key is. A
     * header with nothing in it gives an empty token, which is refused.
     */
    private function takePreviewToken(Request $request): ?string
    {
        if (! $request->headers->has('X-StarSystem-Preview')) {
            return null;
        }

        $token = (string) $request->headers->get('X-StarSystem-Preview');
        $request->headers->remove('X-StarSystem-Preview');
        $request->server->remove('HTTP_X_STARSYSTEM_PREVIEW');

        return $token;
    }

    /**
     * @throws Refusal when the caller asked too often this minute
     */
    private function count(Request $request, ?int $keyId): void
    {
        $allowance = $this->limits->take($keyId, (string) $request->ip());
        $request->attributes->set(RateLimits::class, $allowance);

        if (! $allowance['allowed']) {
            throw Refusal::rateLimited($allowance['retry_after']);
        }
    }

    /**
     * The token the request carries, taken off it so that nothing that
     * records the request later, such as an error report, holds the secret.
     *
     * A Bearer header with nothing after it gives an empty token, which is
     * refused. It is most likely a program whose key was never filled in.
     */
    private function takeToken(Request $request): ?string
    {
        if (preg_match('/^\s*Bearer(?:\s+(.*))?$/i', (string) $request->headers->get('Authorization'), $parts) !== 1) {
            return null;
        }

        $request->headers->remove('Authorization');
        $request->server->remove('HTTP_AUTHORIZATION');
        $request->server->remove('REDIRECT_HTTP_AUTHORIZATION');

        return trim($parts[1] ?? '');
    }

    /**
     * @return list<int>
     */
    private function publicModelIds(): array
    {
        return array_map(fn (PublicModel $model) => $model->modelId, $this->public->models());
    }
}
