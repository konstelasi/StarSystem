<?php

namespace Tests\Feature\Website;

use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Models\Activity;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Frontend\ThemeManager;
use Tests\Concerns\CrossSite;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The Website page, apart from its address table, which SiteTableTest covers.
 * Nothing here needs StarDust.
 */
class SiteControllerTest extends TestCase
{
    use CrossSite, RefreshDatabase, WithWebsiteModule;

    private const PAGE = '/admin/pages/frontend/site';

    private string $themes = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();
    }

    public function test_guests_are_sent_to_sign_in_and_roles_without_the_ability_are_refused()
    {
        $this->asSite($this->defaultSite());

        $this->get(self::PAGE)->assertRedirect(route('login'));

        foreach ([Role::EDITOR, Role::VIEWER] as $role) {
            $this->actingAs($this->memberAs($role))->get(self::PAGE)->assertForbidden();
            $this->actingAs($this->memberAs($role))->put(route('frontend.site.update'), ['theme' => '', 'routes' => []])->assertForbidden();
        }
    }

    public function test_an_administrator_sees_the_themes_the_models_and_the_table()
    {
        $this->asSite($this->defaultSite());
        $this->useThemes(['default', 'studio'], broken: ['bare']);

        $this->actingAs($this->memberAs(Role::ADMINISTRATOR))
            ->get(self::PAGE)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/modules/Page')
                ->where('component', 'SitePage')
                ->where('props.themes.0.name', 'default')
                ->where('props.themes.0.title', 'Default')
                ->where('props.themes.0.version', '1.0.0')
                ->where('props.themes.0.shows_contact_form', true)
                ->where('props.themes.1.name', 'studio')
                ->has('props.themes', 2)
                ->where('props.broken.0.folder', 'bare')
                ->where('props.broken.0.message', fn (string $message) => str_contains($message, 'no theme.json'))
                ->where('props.theme', null)
                ->where('props.defaultTheme', 'default')
                ->where('props.routes', [])
                // No root address, so there are no pages to choose from.
                ->where('props.pages', null)
                ->where('props.models', [])
                ->where('props.editable', true)
            );
    }

    public function test_a_theme_the_site_chose_is_shown_as_chosen_until_it_goes_missing()
    {
        $this->asSite($this->defaultSite());
        $this->useThemes(['default', 'studio']);
        $admin = $this->memberAs(Role::ADMINISTRATOR);

        $this->defaultSite()->update(['theme' => 'studio']);
        $this->actingAs($admin)->get(self::PAGE)->assertInertia(fn (Assert $page) => $page->where('props.theme', 'studio'));

        $this->defaultSite()->update(['theme' => 'deleted']);
        $this->actingAs($admin)->get(self::PAGE)->assertInertia(fn (Assert $page) => $page->where('props.theme', null));
    }

    public function test_someone_who_may_only_view_sees_the_page_and_cannot_save()
    {
        $this->asSite($this->defaultSite());

        $role = Role::create(['tenant_id' => $this->defaultSite()->id, 'name' => 'Watcher']);
        $role->syncAbilities(['frontend.view']);
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        $this->actingAs($user)->get(self::PAGE)->assertOk()->assertInertia(fn (Assert $page) => $page->where('props.editable', false));
        $this->actingAs($user)->put(route('frontend.site.update'), ['theme' => '', 'routes' => []])->assertForbidden();

        // The abilities for the site's name and domains don't reach this page.
        $role->syncAbilities(['site.view', 'site.update']);
        app(SiteAccess::class)->forget();

        $this->actingAs($user)->get(self::PAGE)->assertForbidden();
        $this->actingAs($user)->put(route('frontend.site.update'), ['theme' => '', 'routes' => []])->assertForbidden();
    }

    public function test_the_theme_must_be_installed_and_saving_it_is_logged()
    {
        $this->asSite($this->defaultSite());
        $this->useThemes(['default', 'studio']);
        $admin = $this->memberAs(Role::ADMINISTRATOR);

        $this->actingAs($admin)->put(route('frontend.site.update'), ['theme' => 'nowhere', 'routes' => []])->assertSessionHasErrors(['theme' => 'Pick one of the installed themes.']);
        $this->assertNull($this->defaultSite()->theme);

        $this->actingAs($admin)->put(route('frontend.site.update'), ['theme' => 'studio', 'routes' => []])
            ->assertRedirect(route('admin.module-pages.show', ['module' => 'frontend', 'page' => 'site']))
            ->assertInertiaFlash('toast.message', 'Site saved.');
        $this->assertSame('studio', $this->defaultSite()->theme);

        $row = Activity::query()->where('action', ActivityAction::SITE_UPDATED)->latest('id')->firstOrFail();
        $this->assertSame(['theme' => 'studio'], $row->properties);

        // Saving what is already there logs nothing more.
        $this->actingAs($admin)->put(route('frontend.site.update'), ['theme' => 'studio', 'routes' => []])->assertSessionHasNoErrors();
        $this->assertSame(1, Activity::query()->where('action', ActivityAction::SITE_UPDATED)->count());

        // An empty choice goes back to the default theme.
        $this->actingAs($admin)->put(route('frontend.site.update'), ['theme' => '', 'routes' => []])->assertSessionHasNoErrors();
        $this->assertNull($this->defaultSite()->theme);
        $this->assertSame(['theme' => 'default'], Activity::query()->where('action', ActivityAction::SITE_UPDATED)->latest('id')->firstOrFail()->properties);
    }

    public function test_the_site_says_what_it_is_about_and_keeps_that_through_a_save_without_it()
    {
        $this->asSite($this->defaultSite());
        $admin = $this->memberAs(Role::ADMINISTRATOR);
        $save = fn (array $with) => $this->actingAs($admin)->put(route('frontend.site.update'), ['theme' => '', 'routes' => [], ...$with]);

        $save(['description' => str_repeat('a', 301)])->assertSessionHasErrors('description');
        $save(['description' => " A family\nbakery. "])->assertSessionHasNoErrors();
        $save([])->assertSessionHasNoErrors();

        $this->actingAs($admin)->get(self::PAGE)->assertInertia(fn (Assert $page) => $page->where('props.description', 'A family bakery.'));
        $this->assertSame(['description' => 'A family bakery.'], Activity::query()->where('action', ActivityAction::SITE_UPDATED)->sole()->properties);

        $save(['search' => false, 'assistants' => false])->assertSessionHasNoErrors();
        $save([])->assertSessionHasNoErrors();
        $this->actingAs($admin)->get(self::PAGE)->assertInertia(fn (Assert $page) => $page->where('props.search', false)->where('props.assistants', false));

        $save(['description' => ''])->assertSessionHasNoErrors();
        $this->actingAs($admin)->get(self::PAGE)->assertInertia(fn (Assert $page) => $page->where('props.description', ''));
    }

    public function test_the_contact_form_is_saved_and_choosing_where_it_sends_takes_the_right_to_read()
    {
        $this->asSite($this->defaultSite());
        $admin = $this->memberAs(Role::ADMINISTRATOR);
        $save = fn (User $user, array $contact) => $this->actingAs($user)->put(route('frontend.site.update'), ['theme' => '', 'routes' => [], 'contact' => $contact]);
        $shown = fn () => $this->actingAs($admin)->get(self::PAGE)->inertiaProps('props.contact');

        $save($admin, ['page' => 'Contact us', 'email' => 'nobody', 'note' => str_repeat('a', 301)])->assertSessionHasErrors([
            'contact.page' => "Write the page's address in lowercase letters, digits and single hyphens.",
            'contact.email',
            'contact.note',
        ]);

        $chosen = ['page' => 'contact', 'email' => 'owner@example.com', 'note' => 'We answer within two days.'];
        $save($admin, $chosen)->assertSessionHasNoErrors();
        $this->assertSame($chosen, $shown());

        // The address messages go to stays out of the log.
        $this->assertSame(['contact' => true], Activity::query()->where('action', ActivityAction::SITE_UPDATED)->sole()->properties);

        $role = Role::create(['tenant_id' => $this->defaultSite()->id, 'name' => 'Designer']);
        $role->syncAbilities(['frontend.view', 'frontend.update']);
        $designer = $this->memberAs(Role::VIEWER);
        SiteUser::query()->where('user_id', $designer->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        $save($designer, [...$chosen, 'email' => 'designer@example.com'])->assertSessionHasErrors(['contact.email' => 'Only someone who may read messages can choose where they are sent.']);
        $this->assertSame($chosen, $shown());

        // The rest of the form is theirs to change, and so is switching the emails off.
        $save($designer, [...$chosen, 'note' => ''])->assertSessionHasNoErrors();
        $save($designer, ['page' => 'contact', 'email' => '', 'note' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['page' => 'contact', 'email' => '', 'note' => ''], $shown());

        // A save that leaves the form out keeps it.
        $this->actingAs($admin)->put(route('frontend.site.update'), ['theme' => '', 'routes' => []])->assertSessionHasNoErrors();
        $this->assertSame('contact', $shown()['page']);
    }

    public function test_the_order_of_the_menu_is_saved_and_kept_through_a_save_without_it()
    {
        $this->asSite($this->defaultSite());
        $admin = $this->memberAs(Role::ADMINISTRATOR);
        $save = fn (array $with) => $this->actingAs($admin)->put(route('frontend.site.update'), ['theme' => '', 'routes' => [], ...$with]);
        $stored = fn () => $this->defaultSite()->settings['frontend']['menu'] ?? null;

        $save(['menu' => ['list:3', 'page:12', 'list:3']])->assertSessionHasNoErrors();
        $this->assertSame(['list:3', 'page:12'], $stored());
        $this->assertSame(['menu' => true], Activity::query()->where('action', ActivityAction::SITE_UPDATED)->sole()->properties);

        foreach (['home', 'page:', 'entry:4', 'page:1 2', 'list:'.str_repeat('1', 65)] as $wrong) {
            $save(['menu' => [$wrong]])->assertSessionHasErrors(['menu.0' => "The order of the menu names a line that can't be read. Reload the page and try again."]);
        }

        $save(['menu' => 'page:12'])->assertSessionHasErrors('menu');
        $save(['menu' => array_fill(0, 61, 'page:1')])->assertSessionHasErrors('menu');

        $save([])->assertSessionHasNoErrors();
        $this->assertSame(['list:3', 'page:12'], $stored());
    }

    public function test_a_table_that_is_not_an_array_of_rows_is_refused()
    {
        $this->asSite($this->defaultSite());
        $admin = $this->memberAs(Role::ADMINISTRATOR);

        $this->actingAs($admin)->put(route('frontend.site.update'), ['theme' => ''])->assertSessionHasErrors('routes');
        $this->actingAs($admin)->put(route('frontend.site.update'), ['theme' => '', 'routes' => 'nope'])->assertSessionHasErrors('routes');
        $this->actingAs($admin)->put(route('frontend.site.update'), ['theme' => '', 'routes' => ['nope']])->assertSessionHasErrors('routes.0');
        $this->actingAs($admin)->put(route('frontend.site.update'), ['theme' => '', 'routes' => [[]]])->assertSessionHasErrors(['routes.0' => 'Pick a model for each address.']);
    }

    private function memberAs(string $role): User
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn($role)->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    /**
     * Points the front end at a temporary themes folder holding copies of
     * the bundled theme, and folders that are not themes.
     *
     * @param  list<string>  $themes
     * @param  list<string>  $broken
     */
    private function useThemes(array $themes, array $broken = []): void
    {
        $this->themes = sys_get_temp_dir().DIRECTORY_SEPARATOR.'starsystem-site-'.Str::random(10);
        File::ensureDirectoryExists($this->themes);

        foreach ($themes as $name) {
            File::copyDirectory(base_path('themes/default'), $this->themes.'/'.$name);
            File::put($this->themes.'/'.$name.'/theme.json', json_encode(['name' => ucfirst($name), 'version' => '1.0.0', 'requires' => ['starsystem' => '^0.1']]));
        }

        foreach ($broken as $name) {
            File::ensureDirectoryExists($this->themes.'/'.$name);
        }

        config(['starsystem.themes.path' => $this->themes]);
        $this->app->forgetInstance(ThemeManager::class);

        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->themes));
    }
}
