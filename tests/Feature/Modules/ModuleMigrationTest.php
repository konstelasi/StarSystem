<?php

namespace Tests\Feature\Modules;

use App\Models\Module;
use App\Modules\ModuleException;
use App\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\InteractsWithModules;
use Tests\TestCase;

class ModuleMigrationTest extends TestCase
{
    use InteractsWithModules, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTemporaryModulesFolder();
    }

    public function test_enabling_a_module_runs_its_migrations_once()
    {
        $this->addFixtureModule('Example', withMigrations: true);
        $modules = app(ModuleManager::class);

        $modules->enable('example');

        $this->assertTrue(Schema::hasTable('mod_example_notes'));
        $this->assertTrue(DB::table('migrations')->where('migration', '2026_01_01_000000_create_mod_example_notes_table')->exists());

        // Enabling again after a disable doesn't rerun what already ran.
        $modules->disable('example');
        $modules->enable('example');

        $this->assertSame(1, DB::table('migrations')->where('migration', '2026_01_01_000000_create_mod_example_notes_table')->count());
        $this->assertTrue(Module::where('slug', 'example')->sole()->enabled);
    }

    public function test_uninstalling_with_its_data_rolls_its_migrations_back()
    {
        $this->addFixtureModule('Example', withMigrations: true);
        $modules = app(ModuleManager::class);
        $modules->enable('example');

        $modules->uninstall('example', deleteData: true);

        $this->assertFalse(Schema::hasTable('mod_example_notes'));
        $this->assertFalse(DB::table('migrations')->where('migration', '2026_01_01_000000_create_mod_example_notes_table')->exists());
        $this->assertDirectoryDoesNotExist($this->modulesPath.'/Example');
        $this->assertSame(0, Module::count());
    }

    public function test_the_data_of_a_module_that_is_off_is_removed_by_its_own_classes()
    {
        $path = $this->addFixtureModule('Example', withMigrations: true);
        File::put($path.'/src/DropsNotes.php', '<?php

            namespace Modules\\Example;

            class DropsNotes
            {
                public static function now(): void
                {
                    \Illuminate\Support\Facades\Schema::dropIfExists(\'mod_example_notes\');
                }
            }');
        $migration = $path.'/database/migrations/2026_01_01_000000_create_mod_example_notes_table.php';
        File::put($migration, str_replace("Schema::dropIfExists('mod_example_notes');", '\\Modules\\Example\\DropsNotes::now();', File::get($migration)));

        // What an install holds after the module was switched off, without
        // this request ever having loaded its classes.
        app('migrator')->run([$path.'/database/migrations']);
        Module::create(['slug' => 'example', 'name' => 'Example', 'version' => '1.0.0', 'enabled' => false, 'installed_at' => now()]);

        app(ModuleManager::class)->uninstall('example', deleteData: true);

        $this->assertFalse(Schema::hasTable('mod_example_notes'));
        $this->assertSame(0, Module::count());
        $this->assertDirectoryDoesNotExist($path);
    }

    public function test_a_migration_name_another_module_has_used_is_refused()
    {
        $name = '2026_01_01_000000_create_mod_example_notes_table.php';
        $this->addFixtureModule('Example', withMigrations: true);
        $folder = $this->addFixtureModule('Forms').'/database/migrations';
        File::ensureDirectoryExists($folder);
        // Nothing to run or roll back, under whichever name it gets.
        $empty = '<?php
            return new class extends Illuminate\\Database\\Migrations\\Migration {
                public function up(): void {}
            };';
        File::put($folder.'/'.$name, $empty);
        $modules = app(ModuleManager::class);

        // Forms has run nothing yet, so it holds nobody back.
        $modules->enable('example');

        try {
            $modules->enable('forms');
            $this->fail('The module was switched on.');
        } catch (ModuleException $e) {
            $this->assertSame("Forms can't be switched on, because its migration {$name} has the same name as one of Example. Ask its author to rename it.", $e->getMessage());
        }

        $this->assertSame(['example'], Module::pluck('slug')->all());

        File::delete($folder.'/'.$name);
        $modules->enable('forms');

        $this->assertTrue(Module::where('slug', 'forms')->sole()->enabled);

        // StarSystem's own names are taken too.
        $core = basename((glob(database_path('migrations/*_*.php')) ?: [])[0]);
        File::put($folder.'/'.$core, $empty);
        $this->expectExceptionMessage('has the same name as one of StarSystem.');

        $modules->enable('forms');
    }

    #[TestWith(["Schema::create('notes', fn (\$table) => \$table->id());", 'notes'])]
    #[TestWith(["DB::statement('CREATE TABLE IF NOT EXISTS `ss_notes` (id int)');", 'ss_notes'])]
    #[TestWith(["Schema::rename('nothing', 'mod_other_notes');", 'mod_other_notes'])]
    public function test_a_table_without_the_modules_prefix_is_refused(string $statement, string $table)
    {
        $folder = $this->addFixtureModule('Example').'/database/migrations';
        File::ensureDirectoryExists($folder);
        File::put($folder.'/2026_01_02_000000_make_notes.php', "<?php
            use Illuminate\\Support\\Facades\\DB;
            use Illuminate\\Support\\Facades\\Schema;

            return new class extends Illuminate\\Database\\Migrations\\Migration {
                public function up(): void { {$statement} }
            };");

        try {
            app(ModuleManager::class)->enable('example');
            $this->fail('The module was switched on.');
        } catch (ModuleException $e) {
            $this->assertSame("Example's migrations failed: the table {$table} has to have a name that starts with mod_example_.", $e->getMessage());
        }

        $this->assertFalse(Schema::hasTable($table));
        $this->assertSame(0, Module::count());

        // Everything else may still make tables afterwards.
        DB::statement('create temporary table notes (id int)');
        DB::statement('create table if not exists migrations (id int)');
    }

    public function test_an_upgrade_copied_in_over_ftp_runs_its_new_migrations_when_applied()
    {
        $this->addFixtureModule('Example');
        $modules = app(ModuleManager::class);
        $modules->enable('example');

        // The new version's files arrive by FTP, migrations and all.
        File::copyDirectory(base_path('tests/Fixtures/modules/Example/database'), $this->modulesPath.'/Example/database');
        File::put($this->modulesPath.'/Example/module.json', str_replace('"1.0.0"', '"1.1.0"', File::get($this->modulesPath.'/Example/module.json')));

        $this->assertTrue(collect($modules->overview())->firstWhere('slug', 'example')['updatePending'] ?? false);

        $modules->applyUpdate('example');

        $this->assertTrue(Schema::hasTable('mod_example_notes'));
        $this->assertSame('1.1.0', Module::where('slug', 'example')->sole()->version);
        $this->assertFalse(collect($modules->overview())->firstWhere('slug', 'example')['updatePending'] ?? true);
    }
}
