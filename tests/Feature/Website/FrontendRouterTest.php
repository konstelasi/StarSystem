<?php

namespace Tests\Feature\Website;

use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\PublicAccess\PublicEntries;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use App\Sites\CurrentSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Modules\Frontend\AddressLookup;
use Modules\Frontend\Blocks\NewestEntries;
use Modules\Frontend\FrontendMatch;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\FrontendRouter;
use Modules\Frontend\LlmsText;
use Modules\Frontend\PageRenderer;
use Modules\Frontend\PresentedEntry;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotSortableException;
use StarDust\Read\Entry;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * A StarDust test costs set-up and a drain however small, so each test here
 * checks one whole scenario. The table is written straight into the site's
 * settings, since saving it is FrontendSettingsTest's job.
 */
class FrontendRouterTest extends TestCase
{
    use CrossSite, RefreshDatabase, UsesStarDust, WithWebsiteModule;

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

    public function test_addresses_lead_to_public_entries_only()
    {
        $pages = $this->model('pages');
        $posts = $this->model('posts');

        $home = $this->entry($pages, 'home', 'Welcome');
        $about = $this->entry($pages, 'about', 'About us');
        $old = $this->entry($pages, 'old', 'Old page');
        $hello = $this->entry($posts, 'hello', 'Hello', published: true);
        $draft = $this->entry($posts, 'draft', 'Draft', published: false);
        $gone = $this->entry($posts, 'gone', 'Gone', published: true);

        foreach (range(1, 12) as $n) {
            $this->entry($posts, sprintf('post-%02d', $n), "Post {$n}", published: true);
        }

        // The trash flag is indexed by the tick, as is every filterable field.
        $this->drain();

        $entries = app(EntryManager::class);
        $entries->trash($pages, $entries->get($pages, $old));
        $entries->trash($posts, $entries->get($posts, $gone));

        $this->store([
            $this->row($pages, ['path' => '', 'home_slug' => 'home']),
            $this->row($posts, ['path' => 'blog', 'list' => true, 'published_field' => $this->field($posts, 'published')]),
        ]);

        // The root address is the home entry, and the same entry can be reached by its slug.
        $match = $this->router()->resolve('');
        $this->assertSame(FrontendMatch::HOME, $match->kind);
        $this->assertSame($home, $match->entry?->id);
        $this->assertSame($pages->id, $match->model?->id);
        $this->assertSame($home, $this->router()->resolve('/')->entry?->id);

        // A model at the root address is reached by slug alone.
        $match = $this->router()->resolve('about');
        $this->assertSame(FrontendMatch::ENTRY, $match->kind);
        $this->assertSame($about, $match->entry->id);
        $this->assertSame($pages->id, $match->route->modelId);
        $this->assertSame($about, $this->router()->resolve('/about/')->entry?->id);

        // A model at an address is reached under it.
        $match = $this->router()->resolve('blog/hello');
        $this->assertSame(FrontendMatch::ENTRY, $match->kind);
        $this->assertSame($hello, $match->entry->id);
        $this->assertSame($posts->id, $match->model->id);

        // A trashed entry, an unpublished one and an unknown one are not found.
        foreach (['old', 'blog/gone', 'blog/draft', 'nothing', 'blog/nothing', 'about/x'] as $path) {
            $this->assertSame(FrontendMatch::NONE, $this->router()->resolve($path)->kind, "{$path} should not be found");
        }

        // A model with no row has no pages, even by slug.
        $this->assertSame(FrontendMatch::NONE, $this->router()->resolve('hello')->kind);

        // Anything that cannot be an address or a slug is not asked of StarDust at all.
        foreach (['About', 'a/b/c', 'blog/hello/extra', 'a//b', 'caf'."\u{e9}", 'two words', str_repeat('a', 121)] as $path) {
            $this->assertSame(FrontendMatch::NONE, $this->router()->resolve($path)->kind, "{$path} should not be found");
        }

        // The list shows the published entries, newest first, a page at a time.
        $first = $this->router()->resolve('blog');
        $this->assertSame(FrontendMatch::LIST, $first->kind);
        $this->assertSame($posts->id, $first->route->modelId);
        $this->assertCount(12, $first->page->rows);
        $this->assertSame('post-12', $first->page->rows[0]->fields['slug']);
        $this->assertSame('post-01', $first->page->rows[11]->fields['slug']);
        $this->assertIsString($first->next);

        $second = $this->router()->resolve('blog', $first->next);
        $this->assertCount(1, $second->page->rows);
        $this->assertSame($hello, $second->page->rows[0]->id);
        $this->assertNull($second->next);

        // A cursor StarDust did not issue gives the first page.
        $this->assertSame('post-12', $this->router()->resolve('blog', 'not-a-cursor')->page->rows[0]->fields['slug']);
        $this->assertSame(FrontendMatch::LIST, $this->router()->resolve('blog/')->kind);

        $this->checkPublicEntries($posts, $hello, $draft, $gone);
    }

    public function test_an_address_with_no_list_is_not_a_page_and_a_missing_table_shows_only_the_home_page()
    {
        $this->assertSame(FrontendMatch::HOME, $this->router()->resolve('')->kind);
        $this->assertNull($this->router()->resolve('')->entry);
        $this->assertSame(FrontendMatch::NONE, $this->router()->resolve('about')->kind);

        $posts = $this->model('posts');
        $this->store([$this->row($posts, ['path' => 'blog', 'list' => false])]);

        // No root row, so the home page is empty, and "blog" has no list.
        $this->assertSame(FrontendMatch::HOME, $this->router()->resolve('')->kind);
        $this->assertNull($this->router()->resolve('')->entry);
        $this->assertSame(FrontendMatch::NONE, $this->router()->resolve('blog')->kind);
    }

    public function test_an_address_whose_field_is_not_indexed_yet_is_not_found_and_does_not_fail()
    {
        Exceptions::fake();

        $pages = $this->model('pages');
        $this->entry($pages, 'about', 'About us');
        $this->store([$this->row($pages, ['path' => ''])]);

        $this->assertSame(FrontendMatch::NONE, $this->router()->resolve('about')->kind);
        // Until the tick gives the field a slot, StarDust calls it not filterable.
        Exceptions::assertReported(FieldNotFilterableException::class);
    }

    public function test_another_sites_entry_with_the_same_slug_is_never_returned()
    {
        $here = $this->model('pages');
        $hereId = $this->entry($here, 'about', 'About here');
        $hereRow = $this->row($here, ['path' => '']);

        $other = $this->makeSite(Str::lower(Str::random(12)).'.test');
        $this->asSite($other);
        $there = $this->model('pages');
        $thereId = $this->entry($there, 'about', 'About there');
        $this->store([$this->row($there, ['path' => ''])]);

        $third = $this->makeSite(Str::lower(Str::random(12)).'.test');

        $this->drain();

        $this->asSite($this->site);
        $this->store([$hereRow]);

        $this->assertSame($hereId, $this->router()->resolve('about')->entry?->id);

        $this->asSite($other);
        $this->assertSame($thereId, $this->router()->resolve('about')->entry?->id);

        // A site with no table of its own shows nothing, even naming another site's model.
        $this->asSite($third);
        $this->assertSame(FrontendMatch::NONE, $this->router()->resolve('about')->kind);

        $this->store([$hereRow]);
        $this->assertSame(FrontendMatch::NONE, $this->router()->resolve('about')->kind);
    }

    public function test_a_list_is_read_in_the_order_of_its_page_with_nothing_repeated_or_missed()
    {
        Exceptions::fake();

        $shows = $this->shows();
        $made = [];

        // Equal values and empty ones, more than fit on two pages.
        foreach (range(1, 27) as $n) {
            $values = [
                'title' => $n % 6 === 0 ? null : ['pear', 'Apple', 'fig', 'apple'][$n % 4],
                'day' => $n % 4 === 0 ? null : '2030-01-0'.($n % 3 + 1),
                'price' => $n % 5 === 0 ? null : $n % 4,
                'seats' => $n % 9 === 0 ? null : $n % 7,
            ];
            $made[$this->write($shows, ['slug' => "show-{$n}", ...$values])] = $values;
        }

        // Until the field is indexed, the list is newest first and still there.
        $this->assertSame(array_slice(array_reverse(array_keys($made)), 0, FrontendRouter::LIST_SIZE), $this->order($shows, 'price')[0]);
        Exceptions::assertReported(FieldNotSortableException::class);

        $this->drain();

        foreach (['title', 'day', 'price', 'seats'] as $key) {
            foreach ([false, true] as $down) {
                $expected = array_keys($made);
                usort($expected, function (int $a, int $b) use ($made, $key, $down) {
                    [$x, $y] = [$made[$a][$key], $made[$b][$key]];

                    // Entries without a value are last, whichever way the list runs.
                    if (($x === null) !== ($y === null)) {
                        return $x === null ? 1 : -1;
                    }

                    $by = (is_string($x) ? strcasecmp($x, (string) $y) : $x <=> $y) ?: $a <=> $b;

                    return $down ? -$by : $by;
                });

                $pages = $this->order($shows, $key, $down);

                $this->assertSame([12, 12, 3], array_map(count(...), $pages));
                $this->assertSame($expected, array_merge(...$pages), $key.($down ? ' down' : ' up'));
            }
        }

        // A cursor from another order gives the first page of this one.
        $this->order($shows, 'price');
        $cursor = $this->router()->resolve('shows')->next;
        $pages = $this->order($shows, 'price', true);
        $this->assertSame($pages[0], array_map(fn (Entry $row) => $row->id, $this->router()->resolve('shows', $cursor)->page->rows));
    }

    public function test_what_is_over_is_left_out_by_the_day_in_the_sites_time_zone()
    {
        $this->site->update(['timezone' => 'Asia/Jakarta']);
        $shows = $this->shows();

        foreach ([
            'later' => ['day' => '2030-03-11', 'at' => '2030-03-10T20:00:00+07:00'],
            'yesterday' => ['day' => '2030-03-09', 'at' => '2030-03-09T23:30:00+07:00'],
            'today' => ['day' => '2030-03-10', 'at' => '2030-03-10T00:30:00+07:00'],
            'undated' => ['day' => null, 'at' => null],
        ] as $slug => $values) {
            $this->write($shows, ['slug' => $slug, 'title' => ucfirst($slug), ...$values]);
        }

        $this->drain();

        // One in the morning in Jakarta, which is still the day before in UTC.
        $this->travelTo('2030-03-09T18:00:00Z');

        $slugs = fn (array $rows) => array_map(fn (Entry $row) => $row->fields['slug'], $rows);

        foreach (['day', 'at'] as $key) {
            $this->order($shows, $key, past: true);
            $this->assertSame(['today', 'later'], $slugs($this->router()->resolve('shows')->page->rows), $key);
        }

        $this->order($shows, 'day', true, past: true);
        $match = $this->router()->resolve('shows');
        $this->assertSame(['later', 'today'], $slugs($match->page->rows));
        $this->assertStringContainsString('<time datetime="2030-03-10">10 March 2030</time>', app(PageRenderer::class)->html($match));
        $this->assertStringContainsString('/shows/today.md), 10 March 2030', app(PageRenderer::class)->markdown($match));

        // llms.txt and the "Entries from a list" block read the same list.
        $llms = app(LlmsText::class)->write();
        $this->assertStringNotContainsString('Yesterday', $llms);
        $this->assertStringNotContainsString('Undated', $llms);
        $this->assertLessThan(strpos($llms, '[Today]'), strpos($llms, '[Later]'));
        $this->assertSame(['Later', 'Today'], array_map(fn (PresentedEntry $entry) => $entry->title, app(NewestEntries::class)->of('shows', 3)));

        // What is over keeps its page.
        $this->assertSame(FrontendMatch::ENTRY, $this->router()->resolve('shows/yesterday')->kind);
    }

    public function test_a_later_page_of_a_list_that_has_lost_its_place_shows_the_first_one()
    {
        $shows = $this->shows();
        $made = [];

        foreach (range(2, 14) as $date) {
            $day = sprintf('2030-01-%02d', $date);
            $made[$day] = $this->write($shows, ['slug' => "show-{$date}", 'title' => "Show {$date}", 'day' => $day]);
        }

        $this->drain();
        $this->travelTo('2030-01-01T12:00:00Z');
        // Latest first, so the first page ends with the show of the 3rd and the second holds the one of the 2nd.
        $this->order($shows, 'day', true, past: true);
        $cursor = $this->router()->resolve('shows')->next;
        $rows = fn (?string $cursor) => array_map(fn (Entry $row) => $row->id, $this->router()->resolve('shows', $cursor)->page->rows);
        $this->assertSame([$made['2030-01-02']], $rows($cursor));

        // That show is over, so nothing comes before it that isn't over too.
        $this->travelTo('2030-01-04T12:00:00Z');
        $this->assertCount(11, $rows(null));
        $this->assertSame($rows(null), $rows($cursor));

        // Or it has lost its date, so only shows without one come after it.
        $this->travelTo('2030-01-01T12:00:00Z');
        $entries = app(EntryManager::class);
        $entries->update($shows, $made['2030-01-03'], $entries->normalizeFields($shows, ['slug' => 'show-3', 'title' => 'Show 3', 'day' => null]));
        $this->drain();
        $this->assertCount(12, $rows(null));
        $this->assertSame($rows(null), $rows($cursor));
    }

    /**
     * Gives the shows list this order and reads all its pages.
     *
     * @return list<list<int>> The entry ids, a page at a time.
     */
    private function order(SchemaModel $shows, string $key, bool $down = false, bool $past = false): array
    {
        $this->store([$this->row($shows, [
            'path' => 'shows',
            'list' => true,
            'order_field' => $this->field($shows, $key),
            'order_down' => $down,
            'hide_past' => $past,
        ])]);

        $pages = [];
        $cursor = null;

        do {
            $match = $this->router()->resolve('shows', $cursor);
            $pages[] = array_map(fn (Entry $row) => $row->id, $match->page->rows);
            $cursor = $match->next;
        } while ($cursor !== null && count($pages) < 9);

        return $pages;
    }

    /**
     * @param  array<string, mixed>  $values  As a form sends them.
     */
    private function write(SchemaModel $model, array $values): int
    {
        $entries = app(EntryManager::class);

        return $entries->create($model, $entries->normalizeFields($model, $values));
    }

    private function shows(): SchemaModel
    {
        $result = app(SchemaManager::class)->createModel(new ModelSchema('shows', 'Shows', fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text', filterable: true),
            new FieldSpec((string) Str::uuid(), 'day', 'Day', 'datetime', filterable: true, settings: ['date_only' => true]),
            new FieldSpec((string) Str::uuid(), 'at', 'Starts', 'datetime', filterable: true),
            new FieldSpec((string) Str::uuid(), 'price', 'Price', 'number', filterable: true),
            new FieldSpec((string) Str::uuid(), 'seats', 'Seats', 'range', filterable: true),
        ]));

        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());

        return $result->model;
    }

    /**
     * The rules the entry form needs, on the posts model of the first test.
     */
    private function checkPublicEntries(SchemaModel $posts, int $hello, int $draft, int $gone): void
    {
        $public = app(PublicEntries::class);
        $addresses = app(AddressLookup::class);
        $entries = app(EntryManager::class);
        $route = FrontendRoute::fromArray($this->row($posts, ['path' => 'blog']));
        $withSwitch = new PublicModel($posts->id, $this->field($posts, 'published'));
        $withoutSwitch = new PublicModel($posts->id, null);

        // A slug is taken by any entry not in the trash, published or not.
        $this->assertTrue($addresses->taken($posts, $route, 'hello', null));
        $this->assertFalse($addresses->taken($posts, $route, 'hello', $hello), 'An entry does not clash with itself.');
        $this->assertTrue($addresses->taken($posts, $route, 'draft', null));
        $this->assertFalse($addresses->taken($posts, $route, 'gone', null), 'A slug in the trash can be used again.');
        $this->assertFalse($addresses->taken($posts, $route, 'nothing', null));

        // The same rule applied to an entry already read.
        $this->assertTrue($public->isVisible($entries->get($posts, $hello), $posts, $withSwitch));
        $this->assertFalse($public->isVisible($entries->get($posts, $draft), $posts, $withSwitch));
        $this->assertFalse($public->isVisible($entries->get($posts, $gone), $posts, $withSwitch));
        $this->assertTrue($public->isVisible($entries->get($posts, $draft), $posts, $withoutSwitch), 'Without a published field every entry not in the trash is public.');
        $this->assertFalse($public->isVisible($entries->get($posts, $gone), $posts, $withoutSwitch));

        // And to an entry asked for by its id.
        $this->assertSame($hello, $public->find($posts, $withSwitch, $hello)?->id);

        foreach ([$draft, $gone, 999999] as $hidden) {
            $this->assertNull($public->find($posts, $withSwitch, $hidden));
        }

        // StarDust compares text without regard to case. The exact slug is the one that counts.
        $this->assertNotNull($addresses->bySlug($posts, $withSwitch, $route, 'hello'));
        $this->assertNull($addresses->bySlug($posts, $withSwitch, $route, 'HELLO'));

        // With no published field named, a draft is public.
        $this->assertNotNull($addresses->bySlug($posts, $withoutSwitch, $route, 'draft'));
    }

    private function router(): FrontendRouter
    {
        return $this->app->make(FrontendRouter::class);
    }

    /**
     * Writes rows into the current site's settings as they are. A row holds the
     * address and the published field, so it is stored for both.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function store(array $rows): void
    {
        $site = app(CurrentSite::class)->get();
        $site->update(['settings' => [...($site->settings ?? []), 'frontend' => ['routes' => $rows], 'public_access' => ['models' => $rows]]]);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function row(SchemaModel $model, array $changes = []): array
    {
        return [
            'model_id' => $model->id,
            'path' => 'blog',
            'slug_field' => $this->field($model, 'slug'),
            'title_field' => $this->field($model, 'title'),
            'published_field' => null,
            'list' => false,
            'home_slug' => null,
            'label' => $model->label,
            ...$changes,
        ];
    }

    private function field(SchemaModel $model, string $key): string
    {
        return SchemaField::query()->where('model_id', $model->id)->where('key', $key)->firstOrFail()->id;
    }

    /**
     * A model with slug (text, required, filterable), title and published
     * (checkbox, filterable). Not drained.
     */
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

    private function entry(SchemaModel $model, string $slug, string $title, ?bool $published = null): int
    {
        return app(EntryManager::class)->create($model, [
            'slug' => $slug,
            'title' => $title,
            ...($published === null ? [] : ['published' => $published ? 1 : 0]),
        ]);
    }
}
