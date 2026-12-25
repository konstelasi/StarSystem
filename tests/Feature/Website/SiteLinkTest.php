<?php

namespace Tests\Feature\Website;

use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SchemaManager;
use App\Slots\EntryFormSlot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Frontend\SiteLinkPart;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The link from the form of an entry to its page on the site.
 */
class SiteLinkTest extends TestCase
{
    use CrossSite, RefreshDatabase, UsesStarDust, WithWebsiteModule;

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

    public function test_only_an_entry_with_a_page_on_the_site_links_to_it()
    {
        $entries = app(EntryManager::class);
        $pages = $this->model('pages');
        $posts = $this->model('posts');
        $notes = $this->model('notes');

        $home = $entries->create($pages, ['slug' => 'home', 'title' => 'Home', 'published' => 1]);
        $about = $entries->create($pages, ['slug' => 'about', 'title' => 'About', 'published' => 1]);
        // Saved before their models had an address, so nothing refused these.
        $list = $entries->create($pages, ['slug' => 'blog', 'title' => 'Blog', 'published' => 1]);
        $login = $entries->create($pages, ['slug' => 'login', 'title' => 'Login', 'published' => 1]);
        $build = $entries->create($pages, ['slug' => 'build', 'title' => 'Build', 'published' => 1]);
        $odd = $entries->create($pages, ['slug' => 'https://other.test', 'title' => 'Odd', 'published' => 1]);
        $hello = $entries->create($posts, ['slug' => 'hello', 'title' => 'Hello', 'published' => 1]);
        $draft = $entries->create($posts, ['slug' => 'draft', 'title' => 'Draft', 'published' => 0]);
        $gone = $entries->create($posts, ['slug' => 'gone', 'title' => 'Gone', 'published' => 1]);
        $note = $entries->create($notes, ['slug' => 'note', 'title' => 'Note', 'published' => 1]);
        $this->drain();

        $rows = [
            $this->row($pages, ['path' => '', 'home_slug' => 'home']),
            $this->row($posts, ['path' => 'blog', 'list' => true]),
        ];
        // Notes are public and have no address of their own.
        $this->store($rows, [...$rows, $this->row($notes)]);

        $entries->trash($posts, $entries->get($posts, $gone));

        $site = 'http://'.$this->site->domains[0];
        $this->actingAs(User::factory()->installOwner()->create());

        $parts = function (SchemaModel $model, int $entry) use ($site): array {
            $found = [];

            $this->get($site.route('admin.models.entries.edit', ['model' => $model, 'entry' => $entry], absolute: false))
                ->assertOk()
                ->assertInertia(function (Assert $page) use (&$found) {
                    $found = $page->toArray()['props']['hookSlots']['entry_form'];

                    if ($found !== []) {
                        $this->assertSame('frontend::SiteLink', $found[0]['component']);
                    }
                });

            return $found;
        };
        $link = fn (SchemaModel $model, int $entry): ?string => $parts($model, $entry)[0]['props']['url'] ?? null;
        $preview = fn (SchemaModel $model, int $entry): ?string => $parts($model, $entry)[0]['props']['preview_url'] ?? null;

        foreach ([
            [$pages, $home, $site],
            [$pages, $about, $site.'/about'],
            [$posts, $hello, $site.'/blog/hello'],
        ] as [$model, $entry, $address]) {
            $this->assertSame($address, $link($model, $entry));
            $this->get($address)->assertOk();
        }

        foreach ([[$pages, $list], [$pages, $login], [$pages, $build], [$pages, $odd], [$posts, $draft], [$notes, $note]] as [$model, $entry]) {
            $this->assertNull($link($model, $entry), "Entry {$entry} has no page.");
        }

        // A draft can be previewed before it has a page, and a published entry too.
        $this->assertStringEndsWith("/admin/pages/frontend/preview/{$posts->id}/{$draft}", (string) $preview($posts, $draft));
        $this->assertStringEndsWith("/preview/{$posts->id}/{$hello}", (string) $preview($posts, $hello));
        // The same page without its bar, to show beside the form.
        $this->assertSame($preview($posts, $hello).'?beside=1', $parts($posts, $hello)[0]['props']['beside_url']);
        $this->assertSame(1, $parts($posts, $hello)[0]['props']['version']);
        $this->assertNull($preview($notes, $note));
        $this->assertNull($preview($pages, $odd));

        // The form of an entry in the trash can't be opened, and neither it nor a new entry has a link.
        $part = app(SiteLinkPart::class);
        $user = User::factory()->installOwner()->create();
        $this->assertNull($part->props(new EntryFormSlot($posts, $gone), $user));
        $this->assertNull($part->props(new EntryFormSlot($posts, null), $user));

        // Publishing gives the link with the same save, and a private model takes it away.
        $entries->update($posts, $draft, ['slug' => 'draft', 'title' => 'Draft', 'published' => 1]);
        $this->assertSame($site.'/blog/draft', $link($posts, $draft));
        $this->assertSame(2, $parts($posts, $draft)[0]['props']['version']);

        $this->store($rows, [$rows[0]]);
        $this->assertNull($link($posts, $hello));
        $this->get($site.'/blog/hello')->assertNotFound();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $public
     */
    private function store(array $rows, array $public): void
    {
        $this->site->update(['settings' => ['frontend' => ['routes' => $rows], 'public_access' => ['models' => $public]]]);
    }

    /**
     * A row of the address table, which also says that the model is public.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function row(SchemaModel $model, array $changes = []): array
    {
        $field = fn (string $key) => SchemaField::query()->where('model_id', $model->id)->where('key', $key)->sole()->id;

        return [
            'model_id' => $model->id,
            'path' => $model->slug,
            'slug_field' => $field('slug'),
            'title_field' => $field('title'),
            'published_field' => $field('published'),
            'list' => false,
            'home_slug' => null,
            'label' => $model->label,
            ...$changes,
        ];
    }

    private function model(string $slug): SchemaModel
    {
        return app(SchemaManager::class)->createModel(new ModelSchema($slug, Str::headline($slug), fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
        ]))->model;
    }
}
