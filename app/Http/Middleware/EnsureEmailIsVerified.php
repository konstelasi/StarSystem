<?php

namespace App\Http\Middleware;

use App\Mail\MailSetup;
use App\Models\User;
use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified as Verified;

/**
 * Laravel's `verified`, except that it stands down where mail doesn't work.
 * Nobody there could receive the confirmation link, so asking for it would
 * lock the account out, and many shared hosts have no outgoing mail.
 *
 * It stands down for the install owner too, who is the one to mend mail that
 * is set up wrongly.
 */
class EnsureEmailIsVerified extends Verified
{
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        $user = $request->user();

        if (! MailSetup::configured() || ($user instanceof User && $user->is_install_owner)) {
            return $next($request);
        }

        return parent::handle($request, $next, $redirectToRoute);
    }
}
