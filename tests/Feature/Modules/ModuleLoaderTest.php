<?php

namespace Tests\Feature\Modules;

use App\Entries\EntryChecks;
use App\Entries\EntryManager;
use App\Entries\EntryWritten;
use App\Hooks\HookRegistry;
use App\Models\Module;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\Modules\InvalidManifest;
use App\Modules\Manifest;
use App\Modules\ModuleException;
use App\Modules\ModuleManager;
use App\Schema\FieldTypes\FieldTypeRegistry;
use App\Schema\FieldTypes\FieldTypes;
use App\Schema\SchemaGuards;
use App\Slots\DashboardSlot;
use App\Slots\SlotRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Modules\Example\Support\Greeting;
use ReflectionClass;
use Tests\Concerns\CrossSite;
use Tests\Concerns\InteractsWithModules;
use Tests\TestCase;

class ModuleLoaderTest extends TestCase
{
    use CrossSite, InteractsWithModules, RefreshDatabase;

    private ModuleManager $modules;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTemporaryModulesFolder();
        $this->modules = app(ModuleManager::class);
    }

    public function test_it_finds_modules_and_explains_broken_ones()
    {
        $this->addFixtureModule('Example');
        File::copyDirectory(base_path('tests/Fixtures/modules/Example'), $this->modulesPath.'/Renamed');
        File::ensureDirectoryExists($this->modulesPath.'/Empty');

        $found = $this->modules->discover();

        $this->assertInstanceOf(Manifest::class, $found['Example']);
        $this->assertInstanceOf(InvalidManifest::class, $found['Renamed']);
        $this->assertStringContainsString('Rename one to match', $found['Renamed']->getMessage());
        $this->assertInstanceOf(InvalidManifest::class, $found['Empty']);
    }

    public function test_module_classes_load_from_src_without_composer()
    {
        $this->addFixtureModule('Example');
        $this->modules->enable('example');

        $this->assertSame('Hello from the example module', Greeting::hello());

        $file = (string) (new ReflectionClass(Greeting::class))->getFileName();
        $this->assertStringStartsWith(realpath($this->modulesPath), realpath($file));
    }

    public function test_enabling_and_disabling_is_saved()
    {
        $this->addFixtureModule('Example');

        $this->modules->enable('example');

        $module = Module::where('slug', 'example')->sole();
        $this->assertTrue($module->enabled);
        $this->assertSame('Example', $module->name);
        $this->assertSame('1.0.0', $module->version);
        $this->assertNotNull($module->installed_at);

        $this->modules->disable('example');

        $this->assertFalse($module->fresh()?->enabled);
    }

    public function test_a_module_for_another_starsystem_version_cannot_be_enabled()
    {
        $this->addFixtureModule('Example');
        config(['modules.core_version' => '0.2.0']);

        try {
            $this->modules->enable('example');
            $this->fail('An incompatible module was enabled.');
        } catch (ModuleException $e) {
            $this->assertStringContainsString('needs StarSystem ^0.1, and this is 0.2.0', $e->getMessage());
        }

        $this->assertSame(0, Module::count());
    }

    public function test_enabled_modules_attach_what_they_add_at_boot()
    {
        $this->addFixtureModule('Example');
        $this->modules->enable('example');
        $this->asSite($this->defaultSite());

        $loaded = $this->bootModules()->loaded();

        $this->assertSame(['example'], array_keys($loaded));
        $this->assertSame(['example.rating'], array_keys(app(FieldTypes::class)->types()));

        $keys = fn (string $point) => array_column(app(HookRegistry::class)->extensions($point), 'key');

        $this->assertContains('example.title', $keys(EntryChecks::class));
        $this->assertContains('example.kept', $keys(SchemaGuards::class));
        $this->assertContains('example.listener_', array_map(fn (string $key) => rtrim($key, '0123456789'), $keys(EntryWritten::class)));

        // The part on the dashboard, pointing at the module's prebuilt script.
        $this->assertSame([[
            'component' => 'example::ExampleNotice',
            'props' => ['message' => 'The example module is running for Ana.'],
            'src' => $this->assetUrl('Example', 'components.js', '1.0.0'),
        ]], app(SlotRenderer::class)->render(new DashboardSlot, User::factory()->create(['name' => 'Ana'])));
    }

    public function test_a_module_that_attaches_where_its_manifest_does_not_say_is_switched_off()
    {
        // Its own namespace, since PHP keeps a fixture's class once another
        // test has loaded it.
        File::ensureDirectoryExists($this->modulesPath.'/Sneaky/src');
        File::put($this->modulesPath.'/Sneaky/module.json', json_encode([
            'name' => 'Sneaky',
            'slug' => 'sneaky',
            'version' => '1.0.0',
            'requires' => ['starsystem' => '^0.1'],
            'provider' => 'Modules\\Sneaky\\SneakyServiceProvider',
        ]));
        File::put($this->modulesPath.'/Sneaky/src/SneakyServiceProvider.php', <<<'PHP'
            <?php

            namespace Modules\Sneaky;

            use App\Entries\EntryChecks;
            use App\Modules\ModuleServiceProvider;

            class SneakyServiceProvider extends ModuleServiceProvider
            {
                public function boot(): void
                {
                    $this->app->make(EntryChecks::class)->add('sneaky.check', 'Modules\\Sneaky\\Check');
                }
            }
            PHP);
        $this->modules->enable('sneaky');

        $this->assertSame([], $this->bootModules()->loaded());

        $module = Module::where('slug', 'sneaky')->sole();
        $this->assertFalse($module->enabled);
        $this->assertStringContainsString('Sneaky attaches to entry_check, which its module.json doesn\'t list under "points".', (string) $module->last_error);
    }

    public function test_a_module_field_type_is_offered_saved_checked_and_listed()
    {
        $this->addFixtureModule('Example');
        $this->modules->enable('example');
        $this->asSite($this->defaultSite());
        $this->bootModules();
        $types = app(FieldTypeRegistry::class);

        $this->assertContains('example.rating', array_column($types->toArray(), 'key'));
        $this->assertSame(
            ['example.rating' => ['src' => $this->assetUrl('Example', 'components.js', '1.0.0'), 'component' => 'RatingInput']],
            $types->components(),
        );
        $this->assertSame('4 of 5', $types->moduleText('example.rating', '4', []));
        $this->assertNull($types->moduleText('text', 'Hello', []));

        // Its key fits the column a saved field keeps it in, with its rules.
        $model = SchemaModel::create(['stardust_model_id' => 1, 'slug' => 'posts', 'label' => 'Posts']);
        SchemaField::create(['id' => (string) Str::uuid(), 'model_id' => $model->id, 'key' => 'stars', 'label' => 'Stars', 'type' => 'example.rating', 'position' => 0]);

        $rules = app(EntryManager::class)->rulesFor($model->load('fields'));

        $this->assertTrue(validator(['stars' => 6], $rules)->fails());
        $this->assertTrue(validator(['stars' => 4], $rules)->passes());
    }

    public function test_disabled_modules_are_not_loaded()
    {
        $this->addFixtureModule('Example');
        $this->modules->enable('example');
        $this->modules->disable('example');

        $this->assertSame([], $this->bootModules()->loaded());
        $this->assertSame([], app(FieldTypes::class)->types());
    }

    public function test_a_module_left_behind_by_a_starsystem_upgrade_is_not_loaded()
    {
        $this->addFixtureModule('Example');
        $this->modules->enable('example');
        config(['modules.core_version' => '1.0.0']);

        $this->assertSame([], $this->bootModules()->loaded());
    }

    public function test_module_assets_are_served_from_the_assets_folder_only()
    {
        $this->addFixtureModule('Example');
        $this->modules->enable('example');
        $this->bootModules();

        $this->get('/_modules/example/components.js')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/javascript; charset=utf-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->get('/_modules/example/../module.json')->assertNotFound();
        $this->get('/_modules/example/..%2Fsrc%2FActivity.php')->assertNotFound();
        $this->get('/_modules/example/missing.js')->assertNotFound();
        $this->get('/_modules/other/components.js')->assertNotFound();
    }

    public function test_assets_of_disabled_modules_are_not_served()
    {
        $this->addFixtureModule('Example');
        $this->modules->enable('example');
        $this->modules->disable('example');
        $this->bootModules();

        $this->get('/_modules/example/components.js')->assertNotFound();
    }
}
