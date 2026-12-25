<?php

namespace App\Update\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Says that the version an update just put in place can run. The updater
 * leaves a mark beside its work after a swap, and the first request that
 * the new code answers removes it. While it stays, swap-guard.php counts
 * the update page's failed tries and puts the old files back.
 */
class ConfirmNewVersion
{
    public function __construct(private readonly string $trial) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Read first: the request that swaps the files makes the mark, runs
        // the old version and must not clear it.
        $onTrial = is_file($this->trial);

        $response = $next($request);

        if ($onTrial && $response->getStatusCode() < 500) {
            @unlink($this->trial);
        }

        return $response;
    }
}
