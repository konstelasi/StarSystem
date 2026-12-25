<?php

namespace Tests\Concerns;

use App\Access\AbilityRegistry;
use App\Access\SiteAccess;
use App\Modules\ModuleAutoloader;
use App\Modules\ModuleManager;
use Illuminate\Support\Facades\Route;

/**
 * The website module, switched on as an install has it. It writes a row, so
 * the test needs RefreshDatabase. Tests run with no
 * module on. It loads from the real modules folder, so don't use it together
 * with useTemporaryModulesFolder().
 */
trait WithWebsiteModule
{
    use InteractsWithModules;

    protected function loadWebsiteModule(): void
    {
        $this->app->make(ModuleManager::class)->enable('frontend');
        $this->bootModules();
        $this->app->make(AbilityRegistry::class)->defineGates();
        $this->app->make(SiteAccess::class)->forget();
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();

        $this->beforeApplicationDestroyed(fn () => $this->app->make(ModuleAutoloader::class)->unregister());
    }
}
