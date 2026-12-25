<?php

namespace App\Http\Responses;

use App\Mail\MailSetup;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The one answer to "Forgot password", whether or not the address has an
 * account.
 */
class PasswordResetLinkRequested implements Responsable
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): JsonResponse|RedirectResponse
    {
        $minutes = config()->integer('auth.passwords.users.expire');
        // Without mail the link only reaches the log file.
        $message = MailSetup::configured()
            ? "If that address has an account, a link to choose a new password is on its way. It works for {$minutes} minutes."
            : "If that address has an account, its link is now in this install's log file. It works for {$minutes} minutes.";

        return $request->wantsJson()
            ? new JsonResponse(['message' => $message])
            : back()->with('status', $message);
    }
}
