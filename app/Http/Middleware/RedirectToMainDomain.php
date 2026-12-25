<?php

namespace App\Http\Middleware;

use App\Frontend\AddressConflicts;
use App\Sites\CurrentSite;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a visitor from a site's other listed domains to its main one, so
 * search engines see one address for each public page.
 *
 * It goes on the public pages only. The admin, sign-in and the API answer
 * at every domain, so a main domain that was typed wrong locks nobody out.
 * A domain the site doesn't list is left alone too, so a temporary address
 * keeps working.
 */
class RedirectToMainDomain
{
    public function __construct(
        private readonly CurrentSite $site,
        private readonly AddressConflicts $conflicts,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $site = $this->site->get();
        $main = $site->mainDomain();
        $host = $request->getHost();
        $path = trim($request->path(), '/');

        // A mistyped admin address also lands on the pages' catch-all route,
        // and certificate checks must be answered where they are asked.
        if ($main === null || $host === $main || ! in_array($host, $site->domains, true)
            || ! $request->isMethodSafe() || $this->conflicts->reserved($path) || str_starts_with($path, '.well-known/')) {
            return $next($request);
        }

        $port = $request->getPort();
        $standard = $request->isSecure() ? 443 : 80;
        $address = $request->getScheme().'://'.$main.((int) $port === $standard ? '' : ":{$port}").$request->getRequestUri();

        // Permanent for search engines, but not to be remembered by a browser,
        // so choosing another main domain later can't leave visitors looping.
        return new RedirectResponse($address, 301, ['Cache-Control' => 'public, max-age=0, must-revalidate']);
    }
}
