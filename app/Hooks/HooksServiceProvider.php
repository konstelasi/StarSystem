<?php

namespace App\Hooks;

use Illuminate\Support\ServiceProvider;

class HooksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Not scoped: modules attach once while the app boots,
        // and what they attach must survive into every request the app serves.
        $this->app->singleton(HookRegistry::class);
    }
}
