<?php

namespace App\AiApps\Http;

use App\AiApps\SignIn\ConnectCodes;
use App\AiApps\SignIn\OAuthError;
use App\AiApps\SiteAddress;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Where an app trades the code a browser brought it for the secret of a key.
 */
class TokenController extends Controller
{
    /** Trades allowed per minute from one network address. */
    private const TRADES = 30;

    public function __invoke(Request $request, ConnectCodes $codes): JsonResponse
    {
        if (! SiteAddress::mayCarrySecrets($request)) {
            throw new OAuthError('invalid_request', 'A code is only taken over https.', 403);
        }

        $counter = 'ai-app-trade:'.$request->ip();

        if (! RateLimiter::attempt($counter, self::TRADES, fn () => true)) {
            throw new OAuthError('slow_down', 'Too many attempts. Try again in a minute.', 429, ['Retry-After' => (string) RateLimiter::availableIn($counter)]);
        }

        return new JsonResponse($codes->trade($request->request->all(), SiteAddress::of($request)), 200, ['Cache-Control' => 'no-store']);
    }
}
