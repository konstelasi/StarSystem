<?php

namespace Tests\Feature\Modules;

use App\Access\AbilityRegistry;
use App\Access\SiteAccess;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use App\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\InteractsWithModules;
use Tests\TestCase;

class ModulePageTest extends TestCase
{
    use CrossSite, InteractsWithModules, RefreshDatabase;

    private const URL = '/admin/pages/screens/overview';

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
        $this->useTemporaryModulesFolder();
        $this->addFixtureModule('Screens');
    }

    private function run_screens(): void
    {
        app(ModuleManager::class)->enable('screens');
        $this->bootModules();
        app(AbilityRegistry::class)->defineGates();
        app(SiteAccess::class)->forget();
    }

    private function memberAs(string $role): User
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn($role)->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function changeManifest(array $changes): void
    {
        $file = $this->modulesPath.'/Screens/module.json';
        File::put($file, json_encode([...json_decode(File::get($file), true), ...$changes]));
    }

    public function test_the_host_hands_a_page_to_an_account_that_holds_its_ability()
    {
        $this->run_screens();
        $admin = $this->memberAs(Role::ADMINISTRATOR);

        $this->actingAs($admin)->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/modules/Page')
            ->where('module.slug', 'screens')
            ->where('page.title', 'Overview')
            ->where('src', $this->assetUrl('Screens', 'page.js', '1.2.0'))
            ->where('stylesheet', $this->assetUrl('Screens', 'page.css', '1.2.0'))
            ->where('component', 'Overview')
            ->where('props.greeting', 'Hello, '.$admin->name)
            ->where('problem', null)
            ->where('modulePages.0.href', self::URL)
            ->where('modulePages.0.icon', 'images')
            ->where('modulePages.0.group', 'Content')
        );
    }

    public function test_the_address_of_a_script_changes_when_the_file_does()
    {
        $this->run_screens();
        $manifest = app(ModuleManager::class)->find('screens');
        $script = $this->modulesPath.'/Screens/dist/page.js';
        $before = $manifest->assetUrl('page.js');

        $this->assertSame($before, $manifest->assetUrl('page.js'));

        File::append($script, "\n// changed");
        clearstatcache();
        $longer = $manifest->assetUrl('page.js');
        $this->assertNotSame($before, $longer);

        // The same size, written at another time.
        touch($script, time() + 60);
        clearstatcache();
        $this->assertNotSame($longer, $manifest->assetUrl('page.js'));

        $this->assertStringEndsWith('?v=1.2.0', $manifest->assetUrl('missing.js'));
    }

    public function test_an_account_without_the_ability_is_refused_and_sees_no_item()
    {
        $this->run_screens();
        $viewer = $this->memberAs(Role::VIEWER);

        $this->actingAs($viewer)->get(self::URL)->assertForbidden();
        $this->actingAs($viewer)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('modulePages', []));
    }

    public function test_an_address_a_module_adds_asks_what_every_admin_page_asks()
    {
        $this->run_screens();
        $url = '/admin/pages/screens/save';

        $this->put($url)->assertRedirect(route('login'));

        // A member of another site only, then one here without the ability.
        $stranger = $this->memberAs(Role::ADMINISTRATOR);
        SiteUser::query()->where('user_id', $stranger->id)->delete();
        app(SiteAccess::class)->forget();
        $this->actingAs($stranger)->put($url)->assertRedirect(route('login'));
        $this->assertGuest();
        $this->actingAs($this->memberAs(Role::VIEWER))->put($url)->assertForbidden();

        $this->actingAs($this->memberAs(Role::ADMINISTRATOR))->from(self::URL)->put($url)->assertRedirect(self::URL);
    }

    public function test_a_guest_is_sent_to_sign_in()
    {
        $this->run_screens();

        $this->get(self::URL)->assertRedirect(route('login'));
    }

    public function test_a_page_that_is_not_listed_or_whose_module_is_off_is_not_found()
    {
        $admin = $this->memberAs(Role::ADMINISTRATOR);

        $this->actingAs($admin)->get(self::URL)->assertNotFound();

        $this->run_screens();

        $this->actingAs($admin)->get('/admin/pages/screens/other')->assertNotFound();
        $this->actingAs($admin)->get('/admin/pages/other/overview')->assertNotFound();
    }

    public function test_safe_mode_has_no_pages()
    {
        app(ModuleManager::class)->enable('screens');
        config(['modules.safe_mode' => true]);
        $this->bootModules();

        $this->actingAs($this->memberAs(Role::ADMINISTRATOR))->get(self::URL)->assertNotFound();
    }

    public function test_a_page_built_for_a_newer_ui_is_not_loaded()
    {
        $this->changeManifest(['ui' => 2]);
        $this->run_screens();

        $this->actingAs($this->memberAs(Role::ADMINISTRATOR))->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('src', null)
            ->where('stylesheet', null)
            ->where('problem', 'The Screens module needs a newer StarSystem.')
        );
    }

    public function test_data_that_fails_to_load_is_reported_and_the_script_is_not_loaded()
    {
        $this->run_screens();

        $this->actingAs($this->memberAs(Role::ADMINISTRATOR))->get(self::URL.'?fail=1')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('src', null)
            ->where('problem', 'This page could not load its data. It comes from the Screens module.')
        );
    }
}
