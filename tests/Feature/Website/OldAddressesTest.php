<?php

namespace Tests\Feature\Website;

use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\OldAddress;
use Modules\Frontend\OldAddresses;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * What a visitor meets at an address that shows nothing any more. It is one
 * scenario, because a StarDust test costs set-up and a drain however small.
 */
class OldAddressesTest extends TestCase
{
    use CrossSite, RefreshDatabase, UsesStarDust, WithWebsiteModule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_an_old_address_leads_to_where_its_page_is_now()
    {
        [$pages, $posts] = $this->publish();
        $entries = app(EntryManager::class);

        $this->create($pages, 'home');
        $story = $this->create($pages, 'story');
        $hello = $this->create($posts, 'hello');
        $secret = $this->create($posts, 'secret', published: 0);
        $this->create($pages, 'twin');
        $this->create($posts, 'twin');
        $this->drain();

        $save = $this->save(...);
        $rename = fn (SchemaModel $model, int $id, string $slug, array $also = []) => $save($model, $id, ['slug' => $slug, ...$also]);

        // Saving something else notes nothing.
        $save($pages, $story, ['title' => 'Our story']);
        $this->assertSame(0, OldAddress::query()->count());

        $rename($pages, $story, 'about');
        $moved = $this->leadsTo('/story', '/about');
        $this->assertStringContainsString('max-age=0', (string) $moved->headers->get('Cache-Control'));
        $this->assertStringContainsString('must-revalidate', (string) $moved->headers->get('Cache-Control'));
        $this->assertSame([], $moved->headers->getCookies());
        $this->leadsTo('/story.md', '/about.md');

        // Renamed again, the first address goes straight to the last.
        $rename($pages, $story, 'who');
        $this->leadsTo('/story', '/who');
        $this->leadsTo('/About/?ref=card', '/who?ref=card');

        // Renamed back, the page is there and nothing leads in a circle.
        $rename($pages, $story, 'story');
        $this->visit('/story')->assertOk();
        $this->leadsTo('/who', '/story');
        $this->leadsTo('/about', '/story');

        // An entry that takes an old address is shown there.
        $this->create($pages, 'about');
        $this->drain();
        $this->visit('/about')->assertOk()->assertSee('About');

        // A draft's address is not remembered, and nothing tells it exists.
        $rename($posts, $secret, 'still-secret');
        $this->assertSame(0, OldAddress::query()->where('path', 'blog/secret')->count());

        foreach (['/blog/secret', '/blog/still-secret', '/still-secret.html'] as $path) {
            $this->visit($path)->assertNotFound()->assertHeaderMissing('Location');
        }

        // Taken offline and renamed in one save, the old address waits for the entry to be public again.
        $rename($posts, $hello, 'hullo', ['published' => 0]);
        $this->visit('/blog/hello')->assertNotFound();
        $save($posts, $hello, ['published' => 1]);
        $this->leadsTo('/blog/hello', '/blog/hullo');
        $rename($posts, $hello, 'hello');

        // The last part of an address from another website is enough, when one entry has it.
        foreach (['/2024/05/hello/', '/hello.html', '/news/Hello.php', '/blog/Hello'] as $path) {
            $this->leadsTo($path, '/blog/hello');
        }

        $this->visit('/2024/twin')->assertNotFound();
        $this->visit('//evil.test/nothing-here')->assertHeaderMissing('Location');

        // What the owner wrote wins over a remembered address, and a page that exists wins over both.
        app(OldAddresses::class)->replace("/who /blog/hello\n/shop https://shop.example.com/#open\n/blog/twin /story");
        $this->leadsTo('/who', '/blog/hello');
        $this->visit('/shop?a=1')->assertStatus(301)->assertHeader('Location', 'https://shop.example.com/?a=1#open');
        $this->visit('/blog/twin')->assertOk();

        // Asked for as Markdown, a page here stays Markdown. Another website has no such version.
        $this->leadsTo('/who.md', '/blog/hello.md');
        $this->visit('/shop.md')->assertStatus(301)->assertHeader('Location', 'https://shop.example.com/#open');

        // A page that is found asks nothing about old addresses.
        $asked = [];
        DB::listen(function ($query) use (&$asked) {
            if (str_contains($query->sql, 'ss_old_addresses')) {
                $asked[] = $query->sql;
            }
        });
        $this->visit('/blog/hello')->assertOk();
        $this->assertSame([], $asked);

        // In the trash, neither the page nor its old addresses are found.
        $entries->trash($pages, $entries->get($pages, $story));
        $this->visit('/story')->assertNotFound();
        $this->visit('/about-us/story')->assertNotFound();
        $this->assertSame(1, OldAddress::query()->where('path', 'about')->count());

        // Another site on this install has none of these.
        $other = $this->makeSite(Str::lower(Str::random(12)).'.test', 'Other site');

        foreach (['/who', '/shop', '/2024/05/hello'] as $path) {
            $this->get('http://'.$other->domains[0].$path)->assertNotFound()->assertHeaderMissing('Location');
        }
    }

    public function test_a_remembered_address_stays_with_its_own_entry()
    {
        [$pages, $posts] = $this->publish();

        $this->create($pages, 'home');
        $story = $this->create($pages, 'story');
        $draft = $this->create($pages, 'draft', published: 0);
        $this->drain();

        // A draft that takes the address for a while leaves the memory alone.
        $this->save($pages, $story, ['slug' => 'about']);
        $this->save($pages, $draft, ['slug' => 'story']);
        $this->leadsTo('/story', '/about');
        $this->save($pages, $draft, ['published' => 1]);
        $this->visit('/story')->assertOk();

        // Taken offline, then renamed, then published again, one save each.
        $hello = $this->create($posts, 'hello');
        $secret = $this->create($posts, 'secret', published: 0);
        $this->drain();
        $this->save($posts, $hello, ['published' => 0]);
        $this->save($posts, $hello, ['slug' => 'hullo']);
        $this->visit('/blog/hello')->assertNotFound();
        $this->save($posts, $hello, ['published' => 1]);
        $this->leadsTo('/blog/hello', '/blog/hullo');

        // An entry that was never online at an address leaves nothing behind.
        $this->save($posts, $secret, ['title' => 'Still secret']);
        $this->save($posts, $secret, ['slug' => 'still-secret']);
        $this->assertSame(0, OldAddress::query()->where('path', 'blog/secret')->count());

        // A post taken offline for a while has not moved to the page of the same name.
        $this->create($pages, 'twin');
        $twin = $this->create($posts, 'twin');
        $offer = $this->create($pages, 'offer');
        $this->drain();
        $this->save($posts, $twin, ['published' => 0]);
        $this->visit('/blog/twin')->assertNotFound()->assertHeaderMissing('Location');
        $this->leadsTo('/2024/twin', '/twin');
        // The price of that: an address under "blog" is looked for among posts alone.
        $this->visit('/blog/offer')->assertNotFound()->assertHeaderMissing('Location');

        // A remembered address whose entry is offline is not handed to a stranger.
        $this->save($pages, $offer, ['slug' => 'deal']);
        $this->save($pages, $offer, ['published' => 0]);
        $this->create($posts, 'offer');
        $this->drain();
        $this->visit('/offer')->assertNotFound()->assertHeaderMissing('Location');

        // Once the entry is deleted for good, its old addresses are free again.
        $entries = app(EntryManager::class);
        $entries->trash($pages, $entries->get($pages, $offer));
        $entries->delete($pages, $entries->get($pages, $offer));
        $this->assertSame(0, OldAddress::query()->where('path', 'offer')->count());
        $this->leadsTo('/offer', '/blog/offer');
    }

    public function test_a_model_that_moves_keeps_its_old_list_address()
    {
        [$pages, $posts] = $this->publish();

        $this->create($pages, 'home');
        $this->create($pages, 'twin');
        $this->create($posts, 'twin');
        $hello = $this->create($posts, 'hello');
        $this->drain();

        $this->actingAs(User::factory()->installOwner()->create());
        $move = fn (string $path) => $this->put('http://'.$this->site->domains[0].route('frontend.site.update', absolute: false), [
            'theme' => '',
            'routes' => array_map(
                fn (array $row) => $row['model_id'] === $posts->id ? [...$row, 'path' => $path] : $row,
                $this->site->refresh()->settings['frontend']['routes'],
            ),
        ])->assertSessionHasNoErrors();

        $move('news');
        $this->leadsTo('/blog', '/news');
        $this->leadsTo('/blog/twin', '/news/twin');
        $this->leadsTo('/blog/hello', '/news/hello');

        // Offline, a post under the former address is not swapped for a page.
        $this->save($posts, $hello, ['published' => 0]);
        $this->visit('/blog/hello')->assertNotFound()->assertHeaderMissing('Location');
        $this->save($posts, $hello, ['published' => 1]);

        $move('blog');
        $this->visit('/blog')->assertOk();
        $this->leadsTo('/news', '/blog');
        $this->leadsTo('/news/twin', '/blog/twin');
    }

    /**
     * Pages at the root and posts at "blog", both public by a "published" box.
     *
     * @return array{SchemaModel, SchemaModel}
     */
    private function publish(): array
    {
        config(['starsystem.multisite' => true]);

        $pages = $this->model('pages');
        $posts = $this->model('posts');
        $this->drain();

        $this->site->update(['settings' => [...($this->site->settings ?? []),
            'frontend' => ['routes' => $rows = [
                $this->row($pages, ['path' => '', 'home_slug' => 'home']),
                $this->row($posts, ['path' => 'blog', 'list' => true]),
            ]],
            'public_access' => ['models' => $rows],
        ]]);

        return [$pages, $posts];
    }

    private function create(SchemaModel $model, string $slug, int $published = 1): int
    {
        return app(EntryManager::class)->create($model, ['slug' => $slug, 'title' => Str::headline($slug), 'published' => $published]);
    }

    /**
     * A save takes every value, so what stays the same is read first.
     *
     * @param  array<string, mixed>  $changes
     */
    private function save(SchemaModel $model, int $id, array $changes): void
    {
        $entries = app(EntryManager::class);

        $entries->update($model, $id, [
            ...collect($entries->get($model, $id)->fields)->only(['slug', 'title', 'published'])->all(),
            ...$changes,
        ]);
    }

    private function leadsTo(string $from, string $to): TestResponse
    {
        return $this->visit($from)->assertStatus(301)->assertHeader('Location', 'http://'.$this->site->domains[0].$to);
    }

    private function visit(string $path): TestResponse
    {
        return $this->get('http://'.$this->site->domains[0].$path);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function row(SchemaModel $model, array $changes): array
    {
        $field = fn (string $key) => SchemaField::query()->where('model_id', $model->id)->where('key', $key)->firstOrFail()->id;

        return [
            ...(new FrontendRoute($model->id, '', $field('slug'), $field('title'), false, null, $model->label))->toArray(),
            'published_field' => $field('published'),
            ...$changes,
        ];
    }

    private function model(string $slug): SchemaModel
    {
        $result = app(SchemaManager::class)->createModel(new ModelSchema($slug, Str::headline($slug), fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
        ]));

        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());

        return $result->model;
    }
}
