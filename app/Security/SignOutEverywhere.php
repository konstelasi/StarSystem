<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Ends every session of an account, "Remember me" devices included, and
 * cancels its unused password reset links. For the moments when whoever
 * held a way in must lose it.
 *
 * Sessions stored in the database are deleted. With any other driver they
 * are refused on their next request, because their count is now behind the
 * account's (see EndOutdatedSessions).
 */
class SignOutEverywhere
{
    /**
     * Where a session keeps the count it was started under.
     */
    public const SESSION_KEY = 'session_epoch';

    public function __construct(private readonly Sessions $sessions) {}

    public function __invoke(User $user): void
    {
        $user->forceFill([
            'session_epoch' => $user->session_epoch + 1,
            'remember_token' => Str::random(60),
        ])->save();

        Password::broker()->deleteToken($user);
        $this->sessions->endOthers($user);
    }
}
