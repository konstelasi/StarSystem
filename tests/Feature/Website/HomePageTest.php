<?php

namespace Tests\Feature\Website;

use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Models\Role;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Frontend\OldAddress;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The home page is named by its address. It must not be lost when that address
 * changes, and the owner is told when visitors find none.
 */
class HomePageTest extends TestCase
{
    use RefreshDatabase, UsesStarDust, WithWebsiteModule;

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
        $this->loadWebsiteModule();
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_the_setting_follows_the_home_page_to_its_new_address()
    {
        $entries = app(EntryManager::class);
        $pages = $this->pages();
        $home = $entries->create($pages, ['slug' => 'home', 'title' => 'Hello there', 'published' => 1]);
        $about = $entries->create($pages, ['slug' => 'about', 'title' => 'About', 'published' => 1]);
        $this->drain();
        $this->publish($pages);

        $save = function (int $id, string $slug, int $published) use ($entries, $pages): void {
            $entries->update($pages, $id, ['slug' => $slug, 'title' => 'Hello there', 'published' => $published]);
            $this->drain();
        };
        $chosen = fn (): string => $this->site->refresh()->settings['frontend']['routes'][0]['home_slug'];

        // Renaming another page changes nothing.
        $save($about, 'story', 1);
        $this->assertSame('home', $chosen());

        // The home page stays at "/", and nobody is remembered to have used "/home".
        $save($home, 'welcome', 1);
        $this->assertSame('welcome', $chosen());
        $this->visit('/')->assertOk()->assertSee('Hello there');
        $this->assertSame(0, OldAddress::query()->where('path', 'home')->count());

        // A draft is followed too.
        $save($home, 'welcome', 0);
        $save($home, 'start', 0);
        $this->assertSame('start', $chosen());
        $save($home, 'start', 1);
        $this->visit('/')->assertOk()->assertSee('Hello there');

        // So is one that comes back from the trash under another address.
        $entries->trash($pages, $entries->get($pages, $home));
        $entries->restore($pages, $entries->get($pages, $home), instead: ['slug' => 'front']);
        $this->drain();
        $this->assertSame('front', $chosen());

        // Unless another page has taken its address meanwhile.
        $entries->trash($pages, $entries->get($pages, $home));
        $entries->create($pages, ['slug' => 'front', 'title' => 'New front', 'published' => 1]);
        $this->drain();
        $entries->restore($pages, $entries->get($pages, $home), instead: ['slug' => 'old-front']);
        $this->drain();
        $this->assertSame('front', $chosen());
        $this->visit('/')->assertOk()->assertSee('New front');
    }

    public function test_the_dashboard_says_when_visitors_find_no_home_page()
    {
        $entries = app(EntryManager::class);
        $pages = $this->pages();
        $home = $entries->create($pages, ['slug' => 'home', 'title' => 'Home', 'published' => 1]);
        $this->drain();
        $owner = User::factory()->installOwner()->create();
        $this->actingAs($owner);

        // What the dashboard says about the home page, or null when it says nothing.
        $told = function (): ?array {
            $parts = $this->get($this->address('/dashboard'))->assertOk()->inertiaProps('hookSlots.dashboard');

            return array_column($parts, 'props', 'component')['frontend::HomeMissing'] ?? null;
        };

        // A site without a root address has no home page to miss.
        $this->assertNull($told());

        $this->publish($pages);
        $this->assertNull($told());

        // A published page of a private model is no home page either.
        $public = $this->site->refresh()->settings;
        $private = $public;
        $private['public_access']['models'] = [];
        $this->site->update(['settings' => $private]);
        $this->assertEquals(['address' => 'home', 'url' => '/admin/pages/frontend/site', 'private' => true], $told());
        $this->site->update(['settings' => $public]);
        $this->assertNull($told());

        $missing = ['address' => 'home', 'url' => '/admin/pages/frontend/site', 'private' => false];
        $entries->update($pages, $home, ['slug' => 'home', 'title' => 'Home', 'published' => 0]);
        $this->drain();
        $this->assertEquals($missing, $told());

        $entries->update($pages, $home, ['slug' => 'home', 'title' => 'Home', 'published' => 1]);
        $this->drain();
        $this->assertNull($told());

        $entries->trash($pages, $entries->get($pages, $home));
        $this->assertEquals($missing, $told());

        // The box of the starter site says it while that is being made.
        $settings = $this->site->refresh()->settings;
        $this->site->update(['settings' => array_replace_recursive($settings, ['frontend' => ['start' => ['state' => 'working']]])]);
        $this->assertNull($told());

        $this->publish($pages, null);
        $this->assertSame('', $told()['address']);

        // Someone who may neither see nor change the Website page is not told.
        $editor = User::factory()->create();
        SiteUser::query()->where('user_id', $editor->id)->update(['role_id' => Role::builtIn(Role::EDITOR)->id]);
        app(SiteAccess::class)->forget();
        $this->actingAs($editor);
        $this->assertNull($told());
    }

    private function pages(): SchemaModel
    {
        return app(SchemaManager::class)->createModel(new ModelSchema('pages', 'Pages', fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
        ]))->model;
    }

    private function publish(SchemaModel $pages, ?string $home = 'home'): void
    {
        $field = fn (string $key) => SchemaField::query()->where('model_id', $pages->id)->where('key', $key)->sole()->id;
        $row = [
            'model_id' => $pages->id,
            'path' => '',
            'slug_field' => $field('slug'),
            'title_field' => $field('title'),
            'published_field' => $field('published'),
            'list' => false,
            'home_slug' => $home,
            'label' => 'Pages',
        ];

        $this->site->update(['settings' => ['frontend' => ['routes' => [$row]], 'public_access' => ['models' => [$row]]]]);
    }

    private function visit(string $path): TestResponse
    {
        return $this->get($this->address($path));
    }

    private function address(string $path): string
    {
        return 'http://'.$this->site->domains[0].($path === '/' ? '' : $path);
    }
}
