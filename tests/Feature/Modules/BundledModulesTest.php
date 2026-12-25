<?php

namespace Tests\Feature\Modules;

use App\Models\Module;
use App\Models\User;
use App\Modules\ModuleException;
use App\Modules\ModuleManager;
use App\Modules\ZipInstaller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\BuildsModuleZips;
use Tests\Concerns\InteractsWithModules;
use Tests\TestCase;

class BundledModulesTest extends TestCase
{
    use BuildsModuleZips, InteractsWithModules, RefreshDatabase;

    private string $bundled;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTemporaryModulesFolder();
        $this->bundled = $this->addFixtureModule('Bundled');
        $this->addFixtureModule('Forms');
        config(['modules.enable_bundled' => true]);
    }

    private function enableBundled(): array
    {
        return app(ModuleManager::class)->enableBundled();
    }

    private function enabled(): array
    {
        return Module::query()->where('enabled', true)->pluck('slug')->all();
    }

    public function test_the_migration_switches_on_bundled_modules_only()
    {
        (require database_path('migrations/2026_12_25_100001_enable_bundled_modules.php'))->up();

        $this->assertSame(['bundled'], $this->enabled());
    }

    public function test_a_module_is_switched_on_once_and_a_switch_off_is_kept()
    {
        $this->assertSame(['bundled'], $this->enableBundled());
        $this->assertSame([], $this->enableBundled());

        app(ModuleManager::class)->disable('bundled');

        $this->assertSame([], $this->enableBundled());
        $this->assertSame([], $this->enabled());
    }

    public function test_safe_mode_and_a_headless_install_leave_it_off()
    {
        config(['modules.safe_mode' => true]);
        $this->assertSame([], $this->enableBundled());

        config(['modules.safe_mode' => false, 'modules.enable_bundled' => false]);
        $this->assertSame([], $this->enableBundled());

        $this->assertSame([], $this->enabled());
    }

    public function test_it_can_be_switched_off_but_not_removed()
    {
        $this->enableBundled();

        $this->actingAs(User::factory()->installOwner()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('admin.modules.destroy', 'bundled'))
            ->assertInertiaFlash('toast.message', 'Bundled is part of StarSystem, so it can be turned off but not removed.');

        $this->assertFileExists($this->bundled.'/module.json');
        $this->assertSame(['bundled'], $this->enabled());
        $this->assertTrue(collect(app(ModuleManager::class)->overview())->firstWhere('slug', 'bundled')['bundled'] ?? false);
    }

    public function test_a_zip_cannot_replace_it_or_pose_as_bundled()
    {
        $this->beforeApplicationDestroyed(fn () => $this->deleteZips());

        $this->assertZipRefused(['version' => '9.0.0', 'bundled' => false], "a zip can't replace it");
        $this->assertZipRefused(['name' => 'Other', 'slug' => 'other', 'namespace' => 'Modules\\Bundled'], 'only a module that ships with StarSystem');

        $this->assertSame('1.0.0', app(ModuleManager::class)->read('Bundled')->version);
        $this->assertDirectoryDoesNotExist($this->modulesPath.'/Other');
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function assertZipRefused(array $manifest, string $why): void
    {
        try {
            app(ZipInstaller::class)->install($this->moduleZip('Bundled', 'Bundled', manifest: $manifest));
        } catch (ModuleException $e) {
            $this->assertStringContainsString($why, $e->getMessage());

            return;
        }

        $this->fail('The zip was accepted.');
    }

    public function test_a_bundled_module_with_migrations_is_refused()
    {
        File::ensureDirectoryExists($this->bundled.'/database/migrations');

        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('has migrations');

        $this->enableBundled();
    }
}
