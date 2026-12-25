<?php

namespace App\Api\Http;

use App\Api\RateLimits;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The headers every answer under /api has: who may keep it, which pages may
 * read it and how much of the limit is left. It runs around everything else,
 * so an error the framework raises before any route gets them as well.
 *
 * A web page on another domain may read what needs no key and nothing more.
 * The browser asks first whether it may send Authorization, and the answer
 * leaves that header out, so a key put into a page never works there.
 */
final class ApiHeaders
{
    /** Added to an ETag by a web server that compresses the answer. */
    private const COMPRESSED = '/-(?:gzip|br|deflate|zstd)(?="|$)/';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api', 'api/*')) {
            return $next($request);
        }

        if ($request->isMethod('OPTIONS')) {
            return $this->preflight();
        }

        // Asked before the header is taken off the request.
        $open = preg_match('/^\s*Bearer\b/i', (string) $request->headers->get('Authorization')) !== 1;
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('Vary', 'Authorization');
        $headers->set('X-Content-Type-Options', 'nosniff');

        if ($open) {
            $headers->set('Access-Control-Allow-Origin', '*');
            $headers->set('Access-Control-Expose-Headers', 'ETag, Retry-After, X-RateLimit-Limit, X-RateLimit-Remaining');
        }

        $allowance = $request->attributes->get(RateLimits::class);

        if (is_array($allowance)) {
            $headers->set('X-RateLimit-Limit', (string) $allowance['limit']);
            $headers->set('X-RateLimit-Remaining', (string) $allowance['remaining']);
        }

        if ($response->getStatusCode() >= 400) {
            $headers->set('Cache-Control', 'no-store');
        } elseif (! $open || ! $request->isMethodCacheable()) {
            $headers->set('Cache-Control', 'private, no-store');
        } else {
            $this->letItBeKept($request, $response);
        }

        return $response;
    }

    private function letItBeKept(Request $request, Response $response): void
    {
        $response->headers->set('Cache-Control', 'public, max-age='.max(0, config()->integer('starsystem.api.cache_seconds')));
        $response->setEtag(hash('xxh128', (string) $response->getContent()));

        $asked = $request->headers->get('If-None-Match');

        if ($asked !== null) {
            $request->headers->set('If-None-Match', (string) preg_replace(self::COMPRESSED, '', $asked));
            $response->isNotModified($request);
        }
    }

    private function preflight(): Response
    {
        return new Response('', 204, [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, HEAD',
            'Access-Control-Allow-Headers' => 'If-None-Match',
            'Access-Control-Max-Age' => '86400',
            'Cache-Control' => 'public, max-age=86400',
            'Vary' => 'Authorization',
        ]);
    }
}
