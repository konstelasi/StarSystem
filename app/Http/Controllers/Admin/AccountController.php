<?php

namespace App\Http\Controllers\Admin;

use App\Activity\ActivityAction;
use App\Activity\InstallLog;
use App\Http\Controllers\Controller;
use App\Mail\MailSetup;
use App\Mail\TwoFactorRemoved;
use App\Models\User;
use App\Security\SignOutEverywhere;
use App\Sites\CurrentSite;
use App\Sites\SiteLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Every account of the install, for the install owner to help someone who
 * can't get in. These are acts on the install and not on a site, so no
 * site's role reaches them.
 *
 * The owner's own account is left out. Its way back is the recovery file. So
 * are the accounts API keys act as, which nobody signs in with.
 */
class AccountController extends Controller
{
    private const PAGE_SIZE = 50;

    public function __construct(
        private readonly InstallLog $log,
        private readonly SiteLinks $links,
    ) {}

    public function index(Request $request): Response
    {
        $search = trim($request->string('q')->toString());

        $accounts = User::query()
            ->where('is_install_owner', false)
            ->where('is_api_key', false)
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.addcslashes($search, '\\%_').'%';
                $query->where(fn ($query) => $query->where('name', 'like', $like)->orWhere('email', 'like', $like));
            })
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString()
            ->through(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'twoFactor' => $user->two_factor_secret !== null,
            ]);

        return Inertia::render('admin/Accounts', [
            'accounts' => $accounts,
            'search' => $search,
            'mailConfigured' => MailSetup::configured(),
        ]);
    }

    /**
     * Emails the account a reset link where mail works. Where it doesn't,
     * the link is shown once, and only the install owner ever sees one.
     */
    public function resetLink(User $account): RedirectResponse
    {
        abort_if($account->is_install_owner || $account->is_api_key, 403);

        $mail = MailSetup::configured();
        $token = Password::broker()->createToken($account);

        if ($mail) {
            try {
                $account->sendPasswordResetNotification($token);
            } catch (Throwable $e) {
                report($e);
                Password::broker()->deleteToken($account);
                Inertia::flash('toast', ['type' => 'error', 'message' => 'We could not send the email, so no link was made. Try again later.']);

                return back();
            }

            Inertia::flash('toast', ['type' => 'success', 'message' => "We emailed {$account->name} a link to choose a new password."]);
        } else {
            Inertia::flash('reset', [
                'name' => $account->name,
                'email' => $account->email,
                'link' => $this->links->make(fn () => route('password.reset', ['token' => $token, 'email' => $account->email])),
                'minutes' => config()->integer('auth.passwords.users.expire'),
            ]);
        }

        $this->log->record(ActivityAction::INSTALL_RESET_LINK, $account->email, ['emailed' => $mail]);

        return back();
    }

    /**
     * Turns one account's two-factor off, for someone who lost the phone and
     * the recovery codes. The password, email and roles stay as they are.
     */
    public function removeTwoFactor(Request $request, User $account, SignOutEverywhere $signOut, CurrentSite $site): RedirectResponse
    {
        abort_if($account->is_install_owner || $account->is_api_key, 403);

        $request->validate(['current_password' => ['required', 'string', 'current_password']]);

        if ($account->two_factor_secret === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => "{$account->name} doesn't have two-factor sign-in turned on."]);

            return back();
        }

        $at = now();

        // Not Fortify's action, whose event would write to this site's log
        // as if the person had done it here.
        $account->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_removed_at' => $at,
        ])->save();

        $signOut($account);

        $this->log->record(ActivityAction::INSTALL_TWO_FACTOR_REMOVED, $account->email);

        $told = false;

        if (MailSetup::configured()) {
            try {
                Mail::to($account->email)->send(new TwoFactorRemoved($site->get()->name, $at));
                $told = true;
            } catch (Throwable $e) {
                report($e);
            }
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "Two-factor sign-in is off for {$account->name}. ".($told ? 'We emailed them.' : 'No email was sent, so tell them yourself. They will see a notice when they sign in.')]);

        return back();
    }
}
