<?php

namespace App\Providers;

use App\Blocks\BlockTypeRegistry;
use App\Mail\StoredMailSettings;
use App\Models\User;
use App\Security\SignOutEverywhere;
use App\Sites\CurrentSite;
use App\StarDust\DailyJobs;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CurrentSite::class);
        $this->app->singleton(BlockTypeRegistry::class, fn () => BlockTypeRegistry::withCoreTypes());

        // Settings saved on the Mail page go in before the first mailer is
        // built, whether a request or the scheduled run asks for it.
        $this->app->singleton(StoredMailSettings::class);
        $this->app->resolving('mail.manager', fn () => $this->app->make(StoredMailSettings::class)->apply());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // A session remembers the account's count it began under, so signing
        // out everywhere works with any session driver.
        Event::listen(Login::class, function (Login $event) {
            if ($event->user instanceof User && request()->hasSession()) {
                request()->session()->put(SignOutEverywhere::SESSION_KEY, (int) $event->user->session_epoch);
            }
        });

        // Messages from visitors are kept for a year. The website module shows
        // them, but the core deletes them, so they still go while it is off.
        $this->callAfterResolving(DailyJobs::class, fn (DailyJobs $jobs) => $jobs->add(
            'frontend:prune-messages',
            fn () => DB::table('ss_visitor_messages')->where('created_at', '<', now()->subDays(365))->delete(),
        ));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
