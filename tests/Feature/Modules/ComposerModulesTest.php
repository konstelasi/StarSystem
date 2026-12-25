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

class ComposerModulesTest extends TestCase
{
    use BuildsModuleZips, InteractsWithModules, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTemporaryModulesFolder();
    }

    /**
     * @return array<string, mixed>
     */
    private function listed(string $name): array
    {
        return collect(app(ModuleManager::class)->overview())->sole('name', $name);
    }

    public function test_a_package_is_found_by_its_type_and_starts_switched_off()
    {
        $this->installWithComposer(['acme/starsystem-forms' => 'Forms']);

        $this->assertSame(['acme/starsystem-forms'], array_keys(app(ModuleManager::class)->discover()));
        $this->assertSame('acme/starsystem-forms', $this->listed('Forms')['package']);
        $this->assertFalse($this->listed('Forms')['enabled']);

        app(ModuleManager::class)->enable('forms');

        $this->assertTrue($this->listed('Forms')['enabled']);
        $this->assertSame('acme/starsystem-forms', $this->bootModules()->loaded()['forms']->package);
    }

    public function test_a_package_that_calls_itself_bundled_is_not_switched_on()
    {
        $this->installWithComposer(['acme/bundled' => 'Bundled']);
        config(['modules.enable_bundled' => true]);

        $this->assertSame([], app(ModuleManager::class)->enableBundled());
        $this->assertFalse($this->listed('Bundled')['bundled']);
    }

    public function test_composer_wins_over_a_folder_with_the_same_module()
    {
        $this->addFixtureModule('Forms');
        app(ModuleManager::class)->enable('forms');
        $this->installWithComposer(['acme/forms' => 'Forms']);

        $this->assertSame('acme/forms', $this->bootModules()->loaded()['forms']->package);
        $this->assertSame(['The folder modules/Forms holds this module too and isn\'t used. Delete that folder.'], $this->listed('Forms')['notices']);
    }

    public function test_the_admin_and_a_zip_leave_a_package_alone()
    {
        $vendor = $this->installWithComposer(['acme/forms' => 'Forms']);
        app(ModuleManager::class)->enable('forms');

        $this->actingAs(User::factory()->installOwner()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('admin.modules.destroy', 'forms'), ['delete_data' => 'on'])
            ->assertInertiaFlash('toast.message', 'Forms was installed with Composer, so remove it with `composer remove acme/forms`.');

        $this->assertFileExists($vendor.'/acme/forms/module.json');
        $this->assertTrue(Module::where('slug', 'forms')->sole()->enabled);

        $this->beforeApplicationDestroyed(fn () => $this->deleteZips());
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('composer update acme/forms');

        app(ZipInstaller::class)->install($this->moduleZip('Forms', 'Forms', manifest: ['version' => '9.0.0']));
    }

    public function test_a_newer_package_offers_to_update_its_tables()
    {
        $vendor = $this->installWithComposer(['acme/forms' => 'Forms']);
        app(ModuleManager::class)->enable('forms');

        $file = $vendor.'/acme/forms/module.json';
        File::put($file, json_encode([...json_decode(File::get($file), true), 'version' => '7.0.0']));
        $this->app->forgetInstance(ModuleManager::class);

        $this->assertTrue($this->listed('Forms')['updatePending']);

        app(ModuleManager::class)->applyUpdate('forms');

        $this->assertFalse($this->listed('Forms')['updatePending']);
        $this->assertSame('7.0.0', Module::where('slug', 'forms')->sole()->version);
    }

    public function test_a_package_that_is_gone_is_switched_off_and_its_record_can_be_removed()
    {
        $this->installWithComposer(['acme/forms' => 'Forms']);
        app(ModuleManager::class)->enable('forms');
        $this->installWithComposer([]);

        $this->assertSame([], $this->bootModules()->loaded());
        $this->assertStringContainsString('Its files are gone', (string) $this->listed('Forms')['problem']);

        app(ModuleManager::class)->uninstall('forms', deleteData: false);
        $this->assertSame(0, Module::count());
    }

    public function test_two_packages_with_one_slug_and_a_broken_one_are_explained()
    {
        $vendor = $this->installWithComposer(['acme/forms' => 'Forms', 'other/forms' => 'Forms', 'other/broken' => 'Screens']);
        File::delete($vendor.'/other/broken/module.json');

        $this->assertSame('The package acme/forms holds the module forms too, and that one is used.', $this->listed('other/forms')['problem']);
        $this->assertSame('The module has no module.json.', $this->listed('other/broken')['problem']);
        $this->assertNull($this->listed('Forms')['problem']);
    }
}
