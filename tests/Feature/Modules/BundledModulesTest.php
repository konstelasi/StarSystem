<?php

namespace Tests\Feature\Modules;

use App\Models\Module;
use App\Modules\ModuleException;
use App\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\InteractsWithModules;
use Tests\TestCase;

class BundledModulesTest extends TestCase
{
    use InteractsWithModules, RefreshDatabase;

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

    public function test_a_bundled_module_with_migrations_is_refused()
    {
        File::ensureDirectoryExists($this->bundled.'/database/migrations');

        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('has migrations');

        $this->enableBundled();
    }
}
