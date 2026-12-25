<?php

namespace App\Http\Controllers\Settings;

use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Security\Sessions;
use App\Security\SignOutEverywhere;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    public function __construct(private readonly ActivityLog $activity) {}

    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request, Sessions $sessions): Response
    {
        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            // Where the account is signed in, or null where sessions aren't
            // kept in the database and there is nothing to list.
            'sessions' => $sessions->available() ? $sessions->for($request->user(), $request->session()->getId()) : null,
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        return Inertia::render('settings/Security', $props);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request, Sessions $sessions): RedirectResponse
    {
        $user = $request->user();
        $user->update([
            'password' => $request->password,
        ]);

        // Sessions that aren't in the database can't be deleted. A higher count
        // refuses them, and this browser takes the new one along.
        $user->forceFill(['session_epoch' => $user->session_epoch + 1])->save();
        $request->session()->put(SignOutEverywhere::SESSION_KEY, $user->session_epoch);

        // Whoever else held the old password is signed out with it.
        $sessions->endOthers($request->user(), $request->session()->getId());

        // A reset link asked for earlier would still open the account.
        PasswordBroker::broker()->deleteToken($request->user());

        $this->activity->record(ActivityAction::PASSWORD_CHANGED);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password updated.')]);

        return back();
    }
}
