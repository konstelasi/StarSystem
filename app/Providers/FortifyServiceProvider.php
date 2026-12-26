<?php

namespace App\Providers;

use App\Access\SiteAccess;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Mail\MailSetup;
use App\Models\User;
use App\Sites\SiteLinks;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Fortify has no limiter setting for these routes, so it is added here.
     *
     * @var array<string, string>
     */
    private const LIMITED = [
        'password.email' => 'throttle:password-email',
        'password.confirm.store' => 'throttle:6,1,confirm-password',
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PasswordResetLinkController::class, ForgotPasswordController::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->limitRoutes();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        ResetPassword::createUrlUsing(fn (User $user, string $token) => app(SiteLinks::class)->make(
            fn () => route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()]),
        ));

        // An account signs in only on a site it belongs to (or holds an
        // invitation to). The refusal is the same as a wrong password, so the
        // form never tells a stranger which emails have an account.
        Fortify::authenticateUsing(function (Request $request) {
            $user = User::query()->where(Fortify::username(), $request->input(Fortify::username()))->first();

            if ($user === null) {
                // Takes as long as checking a real password, so the wait
                // doesn't say whether the account exists.
                Hash::make('nobody has this password');

                return null;
            }

            if (Hash::check((string) $request->input('password'), $user->password)
                && app(SiteAccess::class)->maySignIn($user)) {
                return $user;
            }

            return null;
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        // Every way of being signed out ends here, so this is where the pages
        // kept in the browser's history are forgotten.
        Fortify::loginView(function (Request $request) {
            Inertia::clearHistory();

            return Inertia::render('auth/Login', [
                'canResetPassword' => Features::enabled(Features::resetPasswords()),
                'status' => $request->session()->get('status'),
            ]);
        });

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            // The same for every address, so it says nothing about accounts.
            'mailReady' => MailSetup::configured(),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/VerifyEmail', [
            'email' => $request->user()->email,
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/ConfirmPassword'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('password-email', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));
    }

    /**
     * Adds the limiters above to Fortify's routes once they are registered.
     */
    private function limitRoutes(): void
    {
        $this->app->booted(function (): void {
            $routes = Route::getRoutes();
            $routes->refreshNameLookups();

            foreach (self::LIMITED as $name => $middleware) {
                $routes->getByName($name)?->middleware($middleware);
            }
        });
    }
}
