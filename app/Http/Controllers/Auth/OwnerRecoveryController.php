<?php

namespace App\Http\Controllers\Auth;

use App\Activity\ActivityAction;
use App\Activity\InstallLog;
use App\Concerns\PasswordValidationRules;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\RecoveryFile;
use App\Security\SignOutEverywhere;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lets a locked-out install owner back in, for someone who can write files
 * on the host and therefore already controls the site.
 *
 * The page shows a random value that only this browser's session knows. The
 * owner writes it into a file, and only then may this browser set a new
 * password for the owner's account. A value works once, for 30 minutes.
 * Nothing names an account before the file matches.
 */
class OwnerRecoveryController extends Controller
{
    use PasswordValidationRules;

    private const MINUTES = 30;

    private const SESSION_KEY = 'owner_recovery';

    private const DONE_KEY = 'owner_recovery_done';

    public function __construct(private readonly RecoveryFile $file) {}

    public function show(Request $request): Response
    {
        if (is_array($done = $request->session()->get(self::DONE_KEY))) {
            return Inertia::render('auth/OwnerRecovery', ['done' => $done]);
        }

        $value = $this->value($request) ?? $this->issue($request);
        $owner = $this->file->holds($value) ? $this->owner() : null;

        return Inertia::render('auth/OwnerRecovery', [
            'done' => null,
            'value' => $value,
            'fileName' => RecoveryFile::NAME,
            'folder' => 'storage/app',
            'minutes' => self::MINUTES,
            'email' => $owner?->email,
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    /**
     * The "I have saved the file" button, so a mistake is answered.
     */
    public function check(Request $request): RedirectResponse
    {
        $this->proven($request);

        return to_route('owner-recovery');
    }

    public function store(Request $request, SignOutEverywhere $signOut, InstallLog $log): RedirectResponse
    {
        $value = $this->proven($request);

        $data = $request->validate(['password' => $this->passwordRules()]);

        $owner = $this->owner();

        // Claimed before anything changes, so a value can never work twice,
        // even from a replayed session or a file that couldn't be deleted.
        if ($owner === null || ! Cache::add(self::SESSION_KEY.':'.hash('sha256', $value), true, now()->addMinutes(self::MINUTES))) {
            throw $this->refusal();
        }

        $owner->forceFill([
            'password' => $data['password'],
            'pending_email' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        $signOut($owner);

        $log->record(ActivityAction::INSTALL_RECOVERY_USED, $owner->email);

        if (Auth::check()) {
            Auth::guard('web')->logout();
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();
        $request->session()->flash(self::DONE_KEY, ['fileRemoved' => $this->file->delete()]);

        return to_route('owner-recovery');
    }

    /**
     * The value this browser was shown, if the file holds it in time.
     */
    private function proven(Request $request): string
    {
        $value = $this->value($request);

        if ($value === null) {
            throw ValidationException::withMessages(['file' => 'That value has expired. Use the new one shown here.']);
        }

        if (! $this->file->holds($value)) {
            throw $this->refusal();
        }

        return $value;
    }

    private function refusal(): ValidationException
    {
        return ValidationException::withMessages(['file' => 'The file does not hold the value shown here, so nothing was changed.']);
    }

    private function value(Request $request): ?string
    {
        $held = $request->session()->get(self::SESSION_KEY);

        if (! is_array($held) || CarbonImmutable::now()->getTimestamp() - $held['shown_at'] >= self::MINUTES * 60) {
            return null;
        }

        return $held['value'];
    }

    private function issue(Request $request): string
    {
        $value = bin2hex(random_bytes(24));

        $request->session()->put(self::SESSION_KEY, ['value' => $value, 'shown_at' => CarbonImmutable::now()->getTimestamp()]);

        return $value;
    }

    private function owner(): ?User
    {
        return User::query()->where('is_install_owner', true)->first();
    }
}
