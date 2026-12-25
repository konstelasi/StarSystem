<?php

namespace Tests\Feature\Website;

use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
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
 * The home page is named by its address, and must not be lost when that
 * address changes.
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
