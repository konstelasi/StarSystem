<?php

namespace Tests\Feature\Website;

use App\Entries\EntryManager;
use App\Hooks\HookRegistry;
use App\Models\Module;
use App\Models\Role;
use App\Models\SchemaModel;
use App\Modules\ModuleAutoloader;
use App\Modules\ModuleManager;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Concerns\CrossSite;
use Tests\Concerns\InteractsWithModules;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * The website as a module that can be off. Tests start with it off, as an
 * install made with STARSYSTEM_ENABLE_BUNDLED=false does.
 */
class WebsiteModuleTest extends TestCase
{
    use CrossSite, InteractsWithModules, RefreshDatabase, UsesStarDust;

    protected function tearDown(): void
    {
        $this->drain();
        $this->app->make(ModuleAutoloader::class)->unregister();

        parent::tearDown();
    }

    public function test_the_public_pages_come_and_go_with_the_module_and_keep_their_addresses()
    {
        config(['starsystem.multisite' => true]);
        $posts = $this->publishedPost();
        $settings = $this->site->refresh()->settings;
        $site = 'http://'.$this->site->domains[0];

        $this->assertSame(0, Module::query()->count());
        $this->get($site.'/')->assertOk()->assertSee('This site has no public pages.');
        $this->get($site.'/blog/hello')->assertNotFound();
        $this->get($site.'/_themes/default/theme.css')->assertNotFound();

        app(ModuleManager::class)->enable('frontend');
        $this->bootModules();

        $this->get($site.'/blog/hello')->assertOk()->assertSee('Hello post');
        $this->get($site.'/_themes/default/theme.css')->assertOk();

        app(ModuleManager::class)->disable('frontend');
        $this->assertSame($settings, $this->site->refresh()->settings);

        // A booted app keeps its routes, so what the next request would load
        // is asked of a loader of its own.
        $this->assertArrayNotHasKey('frontend', $this->bootModules()->loaded());
    }

    public function test_an_update_switches_the_module_on_and_keeps_a_choice_already_made()
    {
        $migration = require database_path('migrations/2026_12_25_170001_switch_on_the_website_module.php');

        config(['modules.enable_bundled' => false]);
        $migration->up();
        $this->assertSame(0, Module::query()->count());

        // Safe mode switches nothing on, and the website must survive an update made in it.
        config(['modules.enable_bundled' => true, 'modules.safe_mode' => true]);
        $migration->up();
        $this->assertTrue(Module::query()->where('slug', 'frontend')->sole()->enabled);

        app(ModuleManager::class)->disable('frontend');
        $migration->up();
        $this->assertFalse(Module::query()->where('slug', 'frontend')->sole()->enabled);
    }

    public function test_safe_mode_keeps_the_website_up_unless_it_is_told_to_stop_everything()
    {
        $this->useTemporaryModulesFolder();
        File::copyDirectory(base_path('modules/Frontend'), $this->modulesPath.'/Frontend');
        // Says it is bundled, and is not one StarSystem ships.
        $this->addFixtureModule('Bundled');
        app(ModuleManager::class)->enable('frontend');
        app(ModuleManager::class)->enable('bundled');
        $loaded = fn () => array_keys($this->bootModules()->loaded());
        $flag = $this->modulesPath.'/.safe-mode';
        config(['modules.safe_mode_file' => $flag]);

        File::put($flag, '');
        $this->assertSame(['frontend'], $loaded());

        File::put($flag, "all\n");
        $this->assertSame([], $loaded());

        File::delete($flag);
        config(['modules.safe_mode' => 'all']);
        $this->assertSame([], $loaded());

        // Stopping is not switching off.
        $this->assertSame(2, Module::query()->where('enabled', true)->count());
    }

    public function test_an_update_of_starsystem_never_switches_off_a_shipped_module()
    {
        $this->useTemporaryModulesFolder();
        File::copyDirectory(base_path('modules/Frontend'), $this->modulesPath.'/Frontend');
        $this->addFixtureModule('Bundled');
        app(ModuleManager::class)->enable('frontend');
        app(ModuleManager::class)->enable('bundled');

        foreach (['0.2.0', '1.0.0'] as $version) {
            config(['modules.core_version' => $version]);
            // What one boot attached, or the next could not attach it again.
            app(HookRegistry::class)->removeOwnedBy('frontend');

            $this->assertSame(['frontend'], array_keys($this->bootModules()->loaded()), $version);
        }

        // The one that only claims to be shipped is held to what it requires.
        $this->assertFalse(Module::query()->where('slug', 'bundled')->sole()->enabled);
    }

    public function test_each_role_keeps_what_it_could_do_on_the_site_page()
    {
        $watcher = Role::create(['tenant_id' => $this->site->id, 'name' => 'Watcher']);
        $watcher->syncAbilities(['site.view']);
        $designer = Role::create(['tenant_id' => $this->site->id, 'name' => 'Designer']);
        $designer->syncAbilities(['site.view', 'site.update']);
        $writer = Role::create(['tenant_id' => $this->site->id, 'name' => 'Writer']);
        $writer->syncAbilities(['entries.view']);

        (require database_path('migrations/2026_12_25_170002_give_the_website_abilities_to_roles.php'))->up();

        $this->assertEqualsCanonicalizing(['site.view', 'frontend.view'], $watcher->abilities());
        $this->assertEqualsCanonicalizing(['site.view', 'site.update', 'frontend.view', 'frontend.update'], $designer->abilities());
        $this->assertEqualsCanonicalizing(['entries.view'], $writer->abilities());
    }

    public function test_the_installer_has_the_last_word_on_the_module()
    {
        app(ModuleManager::class)->chooseBundled(true);
        $this->assertTrue(Module::query()->where('slug', 'frontend')->sole()->enabled);

        app(ModuleManager::class)->chooseBundled(false);
        $this->assertFalse(Module::query()->where('slug', 'frontend')->sole()->enabled);
    }

    /**
     * A public Posts model at /blog with one published entry.
     */
    private function publishedPost(): SchemaModel
    {
        $slug = (string) Str::uuid();
        $title = (string) Str::uuid();

        $model = app(SchemaManager::class)->createModel(new ModelSchema('posts', 'Posts', fields: [
            new FieldSpec($slug, 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec($title, 'title', 'Title', 'text'),
        ]))->model;

        app(EntryManager::class)->create($model, ['slug' => 'hello', 'title' => 'Hello post']);
        $this->drain();

        $this->site->update(['settings' => [
            'frontend' => ['routes' => [['model_id' => $model->id, 'path' => 'blog', 'slug_field' => $slug, 'title_field' => $title, 'list' => true, 'home_slug' => null, 'label' => 'Journal']]],
            'public_access' => ['models' => [['model_id' => $model->id, 'published_field' => null]]],
        ]]);

        return $model;
    }
}
