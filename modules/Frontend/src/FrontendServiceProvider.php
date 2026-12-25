<?php

namespace Modules\Frontend;

use App\Entries\EntryChecks;
use App\Modules\ModuleServiceProvider;
use App\Schema\SchemaGuards;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;

class FrontendServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ThemeManager::class, fn () => new ThemeManager(
            rtrim(config()->string('starsystem.themes.path'), '/\\'),
            config()->string('starsystem.themes.default'),
        ));
    }

    public function boot(): void
    {
        // Loaded before routes/web.php, so a catch-all page route there can
        // never shadow /_themes.
        $this->loadRoutesFrom(__DIR__.'/../routes.php');

        Event::listen(RequestHandled::class, KeepOutOfSearch::class);

        $this->app->make(EntryChecks::class)->add('frontend.slugs', FrontendSlugs::class);
        $this->app->make(SchemaGuards::class)->add('frontend.addresses', FrontendCheck::class);
    }
}
