<?php

namespace App\Http\Controllers\Admin;

use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Http\Controllers\Controller;
use App\Mail\MailSetup;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Inertia\Inertia;
use Throwable;

/**
 * Emails a member a password reset link, for someone who has forgotten their
 * password and can't ask for a link themselves.
 *
 * A reset link lets whoever opens it sign in as the account, so it only ever
 * goes to the account's own inbox. Where mail doesn't work, only the install
 * owner can make one, on the Accounts page.
 */
class PasswordResetLinkController extends Controller
{
    public function __construct(
        private readonly SiteAccess $access,
        private readonly ActivityLog $activity,
    ) {}

    public function store(Request $request, SiteUser $member): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        abort_unless($this->access->mayManage($actor, $member), 403);

        $user = $member->user;

        if (! MailSetup::configured()) {
            return $this->refuse('Email isn\'t set up here, so only the person who runs this installation can make a reset link for someone.');
        }

        $token = Password::broker()->createToken($user);

        try {
            $user->sendPasswordResetNotification($token);
        } catch (Throwable $e) {
            report($e);
            Password::broker()->deleteToken($user);

            return $this->refuse('We could not send the email, so no link was made. Try again later.');
        }

        $this->activity->record(ActivityAction::USER_RESET_LINK, $member, ['emailed' => true]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "We emailed {$user->name} a link to choose a new password."]);

        return back();
    }

    private function refuse(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return back();
    }
}
