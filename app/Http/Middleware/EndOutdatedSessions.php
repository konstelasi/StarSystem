<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Security\SignOutEverywhere;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out a session that began before its account was last signed out
 * everywhere.
 */
class EndOutdatedSessions
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || (int) $request->session()->get(SignOutEverywhere::SESSION_KEY, 0) === (int) $user->session_epoch) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        abort_if($request->expectsJson(), 401);

        return redirect()->route('login');
    }
}
