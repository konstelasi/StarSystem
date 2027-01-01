<?php

namespace Tests\Feature\Modules;

use App\Models\Module;
use App\Modules\ModuleAutoloader;
use App\Modules\ModuleException;
use App\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionClass;
use Tests\Concerns\InteractsWithModules;
use Tests\TestCase;

class ModuleLibrariesTest extends TestCase
{
    use InteractsWithModules, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTemporaryModulesFolder();
        $this->addFixtureModule('Forms');
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_a_module_brings_its_own_library_and_cannot_replace_one_of_starsystem()
    {
        $own = 'Acme'.Str::random(8);
        $this->assertFalse(class_exists('Cron\MonthField', false), 'The test needs a class nothing has loaded yet.');

        $this->addLibrary('Forms', 'acme/calendar', ["{$own}\\" => 'src/', 'Cron\\' => 'cron/'], [
            'src/Calendar.php' => "<?php namespace {$own}; class Calendar { public static ?string \$cron = null; }",
            'cron/MonthField.php' => '<?php namespace Cron; class MonthField {}',
            'run.php' => "<?php {$own}\\Calendar::\$cron = (new ReflectionClass(Cron\\MonthField::class))->getFileName();",
        ], run: ['run.php']);

        app(ModuleManager::class)->enable('forms');

        $calendar = "{$own}\\Calendar";
        $this->assertTrue(class_exists($calendar));
        $this->assertStringStartsWith((string) realpath(base_path('vendor')), (string) realpath((string) $calendar::$cron));
        $this->assertStringStartsWith((string) realpath($this->modulesPath), (string) realpath((string) (new ReflectionClass($calendar))->getFileName()));
        $this->assertArrayHasKey('forms', $this->bootModules()->loaded());
    }

    public function test_the_library_goes_when_the_module_does_and_can_come_back()
    {
        $own = 'Acme'.Str::random(8);
        $this->addLibrary('Forms', 'acme/calendar', ["{$own}\\" => 'src/'], [
            'src/First.php' => "<?php namespace {$own}; class First {}",
            'src/Second.php' => "<?php namespace {$own}; class Second {}",
        ]);
        $manifest = app(ModuleManager::class)->find('forms');
        $autoloader = app(ModuleAutoloader::class);

        $autoloader->addModule($manifest);
        $this->assertTrue(class_exists("{$own}\\First"));

        $autoloader->removeModule($manifest);
        $this->assertFalse(class_exists("{$own}\\Second"));

        $autoloader->addModule($manifest);
        $this->assertTrue(class_exists("{$own}\\Second"));
    }

    public function test_two_autoloaders_with_one_name_are_refused_instead_of_ending_the_request()
    {
        $suffix = Str::random(20);
        $this->addFixtureModule('Screens');
        $this->addLibrary('Forms', 'acme/calendar', [], [], suffix: $suffix);
        $this->addLibrary('Screens', 'acme/calendar', [], [], suffix: $suffix);

        app(ModuleManager::class)->enable('forms');

        try {
            app(ModuleManager::class)->enable('screens');
            $this->fail('Both modules were switched on.');
        } catch (ModuleException $e) {
            $this->assertStringContainsString('autoloader-suffix', $e->getMessage());
        }

        $this->assertSame(['forms'], Module::query()->pluck('slug')->all());
    }

    public function test_a_library_two_modules_carry_is_named_on_both()
    {
        $this->addFixtureModule('Screens');
        $this->addFixtureModule('Bundled');
        $this->addLibrary('Forms', 'acme/calendar', ['Acme\\Calendar\\' => 'src/'], []);
        $this->addLibrary('Screens', 'acme/calendar', ['Acme\\Calendar\\' => 'src/'], []);

        // Built with a namespace of its own, so it clashes with nothing.
        $this->addLibrary('Bundled', 'acme/calendar', ['Modules\\Bundled\\Vendor\\Acme\\Calendar\\' => 'src/'], []);

        $notices = collect(app(ModuleManager::class)->overview())->pluck('notices', 'slug');
        $expected = ['Forms and Screens both carry the library acme/calendar. PHP can hold only one copy, so the module that loads first decides which one they use.'];

        $this->assertSame($expected, $notices['forms']);
        $this->assertSame($expected, $notices['screens']);
        $this->assertSame([], $notices['bundled']);
    }

    public function test_a_library_that_fails_switches_the_module_off()
    {
        app(ModuleManager::class)->enable('forms');
        $this->addLibrary('Forms', 'acme/broken', [], ['run.php' => '<?php throw new RuntimeException("Needs a newer PHP.");'], run: ['run.php']);

        $this->assertSame([], $this->bootModules()->loaded());
        $this->assertStringContainsString('Needs a newer PHP.', (string) Module::where('slug', 'forms')->sole()->last_error);
    }
}
