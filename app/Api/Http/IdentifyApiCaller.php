<?php

namespace App\Api\Http;

use App\Api\ApiCaller;
use App\Api\ApiKeys;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds out who is asking the content API. A key arrives as
 * `Authorization: Bearer ssk_...`. A request without one, or with the header
 * of another scheme such as a password on the web server, has no key. A key
 * that doesn't work is refused.
 *
 * Needs the site resolved first, since a key belongs to one site.
 */
class IdentifyApiCaller
{
    public function __construct(
        private readonly ApiKeys $keys,
        private readonly PublicAccess $public,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->takeToken($request);

        $request->attributes->set(ApiCaller::class, $token === null
            ? ApiCaller::withoutKey($this->publicModelIds())
            : ApiCaller::withKey($this->keys->authenticate($token, (string) $request->ip())));

        return $next($request);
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
