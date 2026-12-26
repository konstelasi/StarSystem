<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps what a signed-in person saw from whoever uses the browser next.
 */
class KeepSignedInPagesPrivate
{
    public function handle(Request $request, Closure $next): Response
    {
        $signedIn = $request->user() !== null;

        // Back draws a page from the browser's history without asking the
        // server. Encrypted, it can't once the login page has dropped the key.
        Inertia::encryptHistory($signedIn && $this->browserCanEncrypt($request));

        $response = $next($request);

        // A response that chose its own caching keeps it, so files stay cached.
        if ($signedIn && $response->headers->get('Cache-Control') === 'no-cache, private') {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /**
     * Inertia stops updating the history when it is told to encrypt and the
     * browser can't, which is so over plain HTTP. A browser sends the
     * Sec-Fetch headers only where it can, also through a proxy that ends HTTPS.
     */
    private function browserCanEncrypt(Request $request): bool
    {
        return $request->secure() || $request->headers->has('Sec-Fetch-Site');
    }
}
