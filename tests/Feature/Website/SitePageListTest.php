<?php

namespace Tests\Feature\Website;

use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Models\Role;
use App\Models\SchemaField;
use App\Models\SiteUser;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Frontend\FrontendSettings;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The pages the Website page offers as the home page and the page with the
 * contact form, which needs entries and so StarDust. One scenario, because a
 * StarDust test costs set-up and a drain however small.
 */
class SitePageListTest extends TestCase
{
    use CrossSite, RefreshDatabase, UsesStarDust, WithWebsiteModule;

    private const PAGE = '/admin/pages/frontend/site';

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();
    }

    /**
     * StarDust commits on its own connection, so the promotions a test
     * queues outlive its rollback. Finishing them keeps later ticks idle.
     */
    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_the_root_pages_are_offered_by_title_with_drafts_only_for_who_may_see_them()
    {
        $this->asSite($this->defaultSite());

        $result = app(SchemaManager::class)->createModel(new ModelSchema('pages', 'Pages', fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
        ]));
        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());
        $pages = $result->model;
        $this->drain();

        $field = fn (string $key): string => SchemaField::query()->where('model_id', $pages->id)->where('key', $key)->sole()->id;
        app(PublicAccess::class)->put(new PublicModel($pages->id, $field('published')));

        $admin = User::factory()->installOwner()->create();
        $this->actingAs($admin)->put(route('frontend.site.update'), ['theme' => '', 'routes' => [
            ['model_id' => $pages->id, 'path' => '', 'slug_field' => $field('slug'), 'title_field' => $field('title'), 'label' => 'Pages'],
        ]])->assertSessionHasNoErrors();

        $entries = app(EntryManager::class);
        $entries->create($pages, ['slug' => 'welcome', 'title' => 'Welcome', 'published' => 1]);
        $entries->create($pages, ['slug' => 'soon', 'title' => 'Coming soon', 'published' => 0]);
        $trashed = $entries->create($pages, ['slug' => 'gone', 'title' => 'Gone', 'published' => 1]);
        $this->drain();
        $entries->trash($pages, $entries->get($pages, $trashed));

        $welcome = ['address' => 'welcome', 'title' => 'Welcome', 'published' => true];

        // Sorted by title, a draft marked and a trashed page left out.
        $this->actingAs($admin)->get(self::PAGE)->assertInertia(fn (Assert $page) => $page
            ->where('props.pages.model_id', $pages->id)
            ->where('props.pages.complete', true)
            ->where('props.pages.drafts', true)
            ->where('props.pages.rows', [['address' => 'soon', 'title' => 'Coming soon', 'published' => false], $welcome]));

        // Without the right to see the entries, only what visitors find.
        $role = Role::create(['tenant_id' => $this->defaultSite()->id, 'name' => 'Watcher']);
        $role->syncAbilities(['frontend.view']);
        $watcher = User::factory()->create();
        SiteUser::query()->where('user_id', $watcher->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        $this->actingAs($watcher)->get(self::PAGE)->assertInertia(fn (Assert $page) => $page
            ->where('props.pages.drafts', false)
            ->where('props.pages.rows', [$welcome]));

        // Past the most a list offers, the address is typed instead.
        foreach (range(1, 99) as $number) {
            $entries->create($pages, ['slug' => "page-{$number}", 'title' => "Page {$number}", 'published' => 1]);
        }

        $this->actingAs($admin)->get(self::PAGE)->assertInertia(fn (Assert $page) => $page
            ->where('props.pages.complete', false)
            ->has('props.pages.rows', 100));

        $this->assertAFormLeftOpenKeepsNewerAddresses($admin, ['model_id' => $pages->id, 'path' => '', 'slug_field' => $field('slug'), 'title_field' => $field('title'), 'label' => 'Pages']);
    }

    /**
     * Renaming a page moves the settings that name it, which an open form doesn't hear of.
     *
     * @param  array<string, mixed>  $row  The row at the root address.
     */
    private function assertAFormLeftOpenKeepsNewerAddresses(User $admin, array $row): void
    {
        $settings = app(FrontendSettings::class);
        $stored = fn (): array => [$settings->homeAddress(), $settings->contact()['page']];
        $save = fn (string $home, string $contact, array $was, array $with = []) => $this->actingAs($admin)->put(route('frontend.site.update'), [
            'theme' => '',
            'routes' => [[...$row, 'home_slug' => $home]],
            'contact' => ['page' => $contact, 'email' => '', 'note' => ''],
            'was' => $was,
            ...$with,
        ])->assertSessionHasNoErrors();

        $save('welcome', 'soon', ['home' => '', 'contact' => '']);
        $this->assertSame(['welcome', 'soon'], $stored());

        // Both pages are renamed while the form is open, and it then saves another color.
        $settings->moveHomePage('welcome', 'hello');
        $settings->moveContactPage('soon', 'reach-us');
        $save('welcome', 'soon', ['home' => 'welcome', 'contact' => 'soon'], ['color' => '#0b5c6b']);
        $this->assertSame(['hello', 'reach-us'], $stored());
        $this->assertSame('#0b5c6b', $settings->color()?->hex);

        // What the person did change is saved.
        $save('about', '', ['home' => 'hello', 'contact' => 'reach-us']);
        $this->assertSame(['about', ''], $stored());
    }
}
