<?php

namespace Modules\Frontend;

use App\Entries\EntryChecks;
use App\Modules\ModuleServiceProvider;
use App\Schema\SchemaGuards;
use App\Slots\EntryFormSlot;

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

        // The fixed words of public pages, for a theme to ask for in the
        // site's language.
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');

        $this->app->make(EntryChecks::class)->add('frontend.slugs', FrontendSlugs::class);
        $this->app->make(SchemaGuards::class)->add('frontend.addresses', FrontendCheck::class);
        EntryFormSlot::add('frontend.link', SiteLinkPart::class);
    }
}
