<?php

namespace Modules\Frontend;

use App\Blocks\BlockTypes;
use App\Entries\EntryChecks;
use App\Entries\EntryWritten;
use App\Entries\PageChecks;
use App\Modules\ModuleServiceProvider;
use App\Schema\SchemaGuards;
use App\Slots\DashboardSlot;
use App\Slots\EntryFormSlot;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Support\Facades\Event;
use Modules\Frontend\Blocks\ContactBlock;
use Modules\Frontend\Blocks\NewestBlock;
use Modules\Frontend\Blocks\NewestEntries;
use Modules\Frontend\Blocks\ThemeBlocks;
use Modules\Frontend\Contact\ContactForm;
use Modules\Frontend\Contact\HiddenFormPart;
use Modules\Frontend\Contact\UnreadPart;
use Modules\Frontend\Start\StartPart;

class FrontendServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        // Holds the theme of the page being drawn.
        $this->app->scoped(BlockRenderer::class);
        // Holds the lists read for that page.
        $this->app->scoped(NewestEntries::class);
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

        // The plain templates of blocks, which include a partial by name.
        $this->loadViewsFrom(__DIR__.'/../views', 'frontend');

        // The fixed words of public pages, for a theme to ask for in the
        // site's language.
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');

        Event::listen(RequestHandled::class, KeepOutOfSearch::class);

        // A wrong line among the old addresses is named by its number, which
        // trimming the empty lines at the top would shift.
        TrimStrings::except('old_addresses');

        $this->app->make(BlockTypes::class)->add(NewestBlock::KEY, NewestBlock::class);
        $this->app->make(BlockTypes::class)->add(ContactBlock::KEY, ContactBlock::class);
        $this->app->make(BlockTypes::class)->add('frontend.themes', ThemeBlocks::class, 20);
        $this->app->make(EntryChecks::class)->add('frontend.slugs', FrontendSlugs::class);
        $this->app->make(SchemaGuards::class)->add('frontend.addresses', FrontendCheck::class);
        $this->app->make(PageChecks::class)->add('frontend.page', PageCheckForApps::class);
        EntryFormSlot::add('frontend.link', SiteLinkPart::class);
        DashboardSlot::add('frontend.messages', UnreadPart::class);
        DashboardSlot::add('frontend.home', HomeMissingPart::class);
        DashboardSlot::add('frontend.start', StartPart::class);
        DashboardSlot::add('frontend.contact', HiddenFormPart::class, 20);
        EntryWritten::listen(fn (EntryWritten $event) => $this->app->make(OldAddresses::class)->note($event));
        // After the line above, which gives the home page no old address only
        // while the setting still names it by the one it had.
        EntryWritten::listen(fn (EntryWritten $event) => $this->app->make(HomePage::class)->follow($event));
        EntryWritten::listen(fn (EntryWritten $event) => $this->app->make(ContactForm::class)->follow($event));
    }
}
