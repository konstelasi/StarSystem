<?php

namespace App\Http\Controllers\Auth;

use App\Http\Responses\PasswordResetLinkRequested;
use App\Models\User;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;
use Throwable;

/**
 * "Forgot password", answering every address the same way.
 *
 * The answer, the time it takes and a broken mail server would otherwise
 * each tell a stranger which addresses have an account. The mail goes out
 * in the same PHP process after the answer is sent, so no worker is needed.
 */
class ForgotPasswordController extends PasswordResetLinkController
{
    public function store(SendPasswordResetLinkRequest $request): Responsable
    {
        $this->broker()->sendResetLink(
            ['email' => Str::lower($request->string('email')->toString())],
            function (User $user, string $token): void {
                defer(fn () => $this->send($user, $token));
            },
        );

        return new PasswordResetLinkRequested;
    }

    private function send(User $user, string $token): void
    {
        try {
            $user->sendPasswordResetNotification($token);
        } catch (Throwable $e) {
            report($e);

            // A token left behind would hold back the next try.
            Password::broker(config('fortify.passwords'))->deleteToken($user);
        }
    }
}
