<?php

namespace Modules\Faulty;

use App\Entries\EntryChecks;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * Adds an entry check, then throws while registering or booting, as set by the
 * `faulty.fail_in` config key. A plain ServiceProvider, to show modules
 * don't have to extend ModuleServiceProvider.
 */
class FaultyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make(EntryChecks::class)->add('faulty.check', Check::class);

        if (config('faulty.fail_in') === 'register') {
            throw new RuntimeException('Faulty broke while registering.');
        }
    }

    public function boot(): void
    {
        if (config('faulty.fail_in') === 'boot') {
            throw new RuntimeException('Faulty broke while booting.');
        }
    }
}
