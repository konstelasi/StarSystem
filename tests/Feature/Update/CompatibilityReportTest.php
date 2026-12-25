<?php

namespace Tests\Feature\Update;

use App\Models\Module;
use App\Models\Site;
use App\Modules\ModuleManager;
use App\Update\CompatibilityReport;
use App\Update\OwnerFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithModules;
use Tests\TestCase;

/**
 * What an update to a version would leave behind, against a temporary
 * install with its own modules and themes.
 */
class CompatibilityReportTest extends TestCase
{
    use InteractsWithModules;
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTemporaryModulesFolder();

        $this->root = sys_get_temp_dir().'/starsystem-compat-'.Str::random(10);
        File::ensureDirectoryExists($this->root.'/themes');
        config(['starsystem.themes.path' => $this->root.'/themes']);

        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->root));
    }

    public function test_it_names_the_modules_that_refuse_the_version_and_what_happens_to_each(): void
    {
        $this->addFixtureModule('Example');
        $this->addFixtureModule('Forms');
        Module::create(['slug' => 'example', 'name' => 'Example', 'version' => '1.0.0', 'enabled' => true, 'installed_at' => now()]);

        $found = array_column($this->report()->for('0.2.0'), null, 'name');

        $this->assertSame(['Example', 'Forms'], array_keys($found));
        $this->assertSame('^0.1', $found['Example']['requires']);
        $this->assertStringContainsString('switches it off', $found['Example']['effect']);
        $this->assertStringContainsString('It is off now', $found['Forms']['effect']);
    }

    public function test_it_names_nothing_for_a_version_they_accept_or_one_it_cannot_compare(): void
    {
        $this->addFixtureModule('Example');
        $this->theme('mine', '^0.1');

        $this->assertSame([], $this->report()->for('0.1.5'));
        $this->assertSame([], $this->report()->for('0.1.5-beta.1'));
        $this->assertSame([], $this->report()->for('next'));
    }

    public function test_it_leaves_out_shipped_modules_and_those_composer_installed(): void
    {
        $this->addFixtureModule('Bundled');
        $this->installWithComposer(['acme/forms' => 'Forms']);
        File::copyDirectory(base_path('modules/Frontend'), $this->modulesPath.'/Frontend');

        // Only the folder that claims to ship and isn't on the list is left.
        $names = array_column($this->report()->for('9.0.0'), 'name');

        $this->assertSame(['Bundled'], $names);
    }

    public function test_it_says_what_happens_to_each_theme(): void
    {
        $this->theme('default', '^0.1', 'Plain');
        $this->theme('chosen', '^0.1', 'Chosen');
        $this->theme('spare', '^0.1', 'Spare');
        $this->theme('ready', '>=0.1', 'Ready');
        Site::query()->whereKey(1)->update(['theme' => 'chosen']);

        $found = array_column($this->report()->for('0.2.0'), 'effect', 'name');

        $this->assertSame(['Chosen', 'Plain', 'Spare'], array_keys($found));
        $this->assertStringContainsString('Sites that chose it', $found['Chosen']);
        $this->assertStringContainsString('moves it aside', $found['Plain']);
        $this->assertStringContainsString('No site uses it', $found['Spare']);
    }

    public function test_a_shipped_theme_nobody_changed_is_left_out(): void
    {
        $this->theme('default', '^0.1', 'Plain');
        File::ensureDirectoryExists($this->root.'/bootstrap');
        File::put($this->root.'/'.OwnerFiles::MANIFEST, (string) json_encode(['themes/default' => OwnerFiles::fingerprint($this->root.'/themes/default')]));

        $this->assertSame([], $this->report()->for('0.2.0'));

        File::put($this->root.'/themes/default/mine.css', 'body {}');

        $this->assertSame(['Plain'], array_column($this->report()->for('0.2.0'), 'name'));
    }

    private function report(): CompatibilityReport
    {
        return new CompatibilityReport($this->root, $this->app->make(ModuleManager::class));
    }

    private function theme(string $folder, string $requires, string $name = 'Mine'): void
    {
        File::ensureDirectoryExists("{$this->root}/themes/{$folder}");
        File::put("{$this->root}/themes/{$folder}/theme.json", (string) json_encode([
            'name' => $name,
            'version' => '1.0.0',
            'requires' => ['starsystem' => $requires],
        ]));
    }
}
