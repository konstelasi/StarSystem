<?php

namespace Tests\Feature\Website;

use App\Entries\EntryManager;
use App\Files\File;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SchemaManager;
use App\StarDust\StarDustService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Frontend\PageCheck;
use Modules\Frontend\PageCheckForApps;
use RuntimeException;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * What the form of an entry says a visitor would trip over on its page.
 */
class PageCheckTest extends TestCase
{
    use CrossSite, RefreshDatabase, UsesStarDust, WithWebsiteModule;

    private SchemaModel $pages;

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
        $this->loadWebsiteModule();
        Http::preventStrayRequests();

        $this->pages = app(SchemaManager::class)->createModel(new ModelSchema('pages', 'Pages', fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'rich_text'),
            new FieldSpec((string) Str::uuid(), 'link', 'Link', 'url', settings: ['own_site' => true]),
            new FieldSpec((string) Str::uuid(), 'photo', 'Photo', 'file'),
            new FieldSpec((string) Str::uuid(), 'content', 'Content', 'blocks'),
        ]))->model;

        $field = fn (string $key) => SchemaField::query()->where('model_id', $this->pages->id)->where('key', $key)->sole()->id;
        $row = [
            'model_id' => $this->pages->id, 'path' => '', 'slug_field' => $field('slug'), 'title_field' => $field('title'),
            'published_field' => $field('published'), 'list' => false, 'home_slug' => 'home', 'label' => 'Pages',
        ];
        $this->site->update(['settings' => [
            'frontend' => ['routes' => [$row], 'old_addresses' => []],
            'public_access' => ['models' => [$row]],
        ]]);

        $this->actingAs(User::factory()->installOwner()->create());
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_links_that_lead_nowhere_are_named()
    {
        $entries = app(EntryManager::class);
        $entries->create($this->pages, ['slug' => 'home', 'title' => 'Home', 'published' => 1]);
        $entries->create($this->pages, ['slug' => 'about', 'title' => 'About', 'published' => 1]);
        $entries->create($this->pages, ['slug' => 'secret', 'title' => 'Secret', 'published' => 0]);
        $file = $this->file('menu.pdf', 'application/pdf');
        $this->drain();

        $domain = $this->site->domains[0];
        $good = [
            '/', '/about', '/About?from=home#hours', 'about', './about.md', '/login', '/admin', '#hours', '?page=2',
            "/files/{$file->uuid}/menu.pdf", $file->url(), "http://{$domain}/about",
            'tel:+62274123456', 'mailto:hello@example.com', 'https://another.test/nowhere', '//another.test/nowhere',
        ];
        $bad = [
            '/pricelist', '/secret', 'services', "http://{$domain}/gone",
            '/files/'.Str::uuid().'/old.pdf', 'www.another.test',
        ];
        $examples = ['#', 'https://example.com', 'http://shop.example.org/buy'];

        $text = fn (array $links) => implode('', array_map(fn (string $link) => '<p><a href="'.e($link).'">Read</a></p>', $links));
        // The draft links to itself, which is no problem to report.
        $right = $entries->create($this->pages, ['slug' => 'mine', 'title' => 'Mine', 'published' => 0, 'body' => $text([...$good, '/mine'])]);
        // The url field is read after the body. The words are an eleventh problem, one too many.
        $wrong = $entries->create($this->pages, [
            'slug' => 'wrong', 'title' => 'Wrong', 'published' => 1, 'link' => '/from-a-url-field',
            'body' => $text([...$bad, ...$examples, '/pricelist']).'<p>lorem ipsum</p>',
        ]);
        $this->drain();

        $this->assertSame([], $this->problems($right));
        $this->assertSame([
            ...array_map(fn (string $link) => "The link {$link} leads to no page that visitors can open.", $bad),
            ...array_map(fn (string $link) => "The link {$link} was left over from an example.", $examples),
            'The link /from-a-url-field leads to no page that visitors can open.',
        ], $this->problems($wrong));
    }

    public function test_leftover_words_and_pictures_with_no_alternative_text_are_named()
    {
        $oven = $this->file('oven.jpg', 'image/jpeg');
        $shop = $this->file('shop.jpg', 'image/jpeg', 'The shop front');
        $form = $this->file('form.pdf', 'application/pdf');

        $entries = app(EntryManager::class);
        $wrong = $entries->create($this->pages, [
            'slug' => 'wrong', 'title' => '[Insert title]', 'published' => 1,
            'body' => '<p>Visit us at [Your <strong>address</strong>] [sic] [additional] [1].</p><p>Lorem Ipsum dolor.</p>'
                .'<p><img src="/files/abc/our%20team.png" alt=""><img src="/files/abc/ok.png" alt="Our team"></p>',
            'photo' => $form->uuid,
            'content' => [
                ['type' => 'hero', 'data' => ['title' => '[NAMA ANDA]', 'picture' => $oven->uuid, 'button_text' => 'Call', 'button_link' => '/nowhere']],
                ['type' => 'picture', 'data' => ['picture' => $shop->uuid, 'caption' => 'Ring [Your phone number]']],
                ['type' => 'gallery', 'data' => ['pictures' => [$oven->uuid, $shop->uuid]]],
            ],
        ]);
        $fine = $entries->create($this->pages, [
            'slug' => 'fine', 'title' => 'Fine [2026]', 'published' => 1, 'body' => '<p>Nothing <a href="/wrong">wrong</a>.</p>', 'photo' => $shop->uuid,
            // Visitors don't get a hidden block, so nothing in it can trip them.
            'content' => [
                ['type' => 'hero', 'data' => ['title' => '[Insert title]', 'picture' => $oven->uuid, 'button_text' => 'Call', 'button_link' => '/nowhere'], 'hidden' => true],
                ['type' => 'text', 'data' => ['body' => '<p><a href="/gone">lorem ipsum</a></p>'], 'hidden' => true],
            ],
        ]);
        $this->drain();

        $alt = "has no alternative text, which is read aloud to people who can't see it.";
        $this->assertSame([
            'The link /nowhere leads to no page that visitors can open.',
            'The page still says "[Insert title]".',
            'The page still says "[Your address]".',
            'The page still says "Lorem Ipsum".',
            'The page still says "[NAMA ANDA]".',
            'The page still says "[Your phone number]".',
            "The picture our team.png {$alt}",
            "The picture oven.jpg {$alt}",
        ], $this->problems($wrong));
        $this->assertSame([], $this->problems($fine));

        // A check that fails leaves the form of the entry as it was.
        Exceptions::fake();
        $this->mock(PageCheck::class)->shouldReceive('problems')->andThrow(new RuntimeException('Broken.'));

        $this->assertSame([], $this->problems($wrong));
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_newest_entries_block_that_names_no_list_is_named()
    {
        $settings = $this->site->settings;
        // A list that has nothing in it yet is no mistake.
        $events = [...$settings['frontend']['routes'][0], 'path' => 'events', 'list' => true];
        $settings['frontend']['routes'][] = $events;
        $settings['public_access']['models'][] = $events;
        $this->site->update(['settings' => $settings]);

        $newest = fn (string $list, bool $hidden = false) => ['type' => 'frontend.newest', 'data' => ['list' => $list], ...($hidden ? ['hidden' => true] : [])];
        $entry = app(EntryManager::class)->create($this->pages, ['slug' => 'home', 'title' => 'Home', 'published' => 1, 'content' => [
            $newest('events'), $newest('/Events/'), $newest("http://{$this->site->domains[0]}/events"),
            $newest('blog'), $newest('old-news', hidden: true),
        ]]);
        $this->drain();

        $this->assertSame(["The block Entries from a list names blog, a list that this website doesn't have."], $this->problems($entry));
    }

    public function test_no_more_is_asked_than_the_sentences_that_are_shown_need()
    {
        $settings = $this->site->settings;
        $news = [...$settings['frontend']['routes'][0], 'path' => 'news', 'list' => true];
        $settings['frontend']['routes'][] = $news;
        $settings['public_access']['models'][] = $news;
        $this->site->update(['settings' => $settings]);

        $entries = app(EntryManager::class);
        $entries->create($this->pages, ['slug' => 'home', 'title' => 'Home', 'published' => 1]);
        $page = fn (string $slug, array $links) => $entries->create($this->pages, [
            'slug' => $slug, 'title' => 'Links', 'published' => 1,
            'body' => implode('', array_map(fn (string $link) => "<p><a href=\"{$link}\">Read</a></p>", $links)),
        ]);
        $missing = array_map(fn (int $number) => "/missing-{$number}", range(1, 20));
        $none = $page('none', []);
        $list = $page('listed', ['/news']);
        $ten = $page('ten', array_slice($missing, 0, 10));
        $twenty = $page('twenty', $missing);
        $this->drain();

        // What only a first request reads is out of the way.
        $this->problems($none);

        $this->assertSame([], $this->problems($list));
        $this->assertSame($this->queries($none), $this->queries($list));

        $this->assertCount(10, $this->problems($ten));
        $this->assertSame($this->problems($ten), $this->problems($twenty));
        $this->assertSame($this->queries($ten), $this->queries($twenty));
    }

    public function test_whoever_can_wait_hears_that_not_every_link_was_followed()
    {
        $entries = app(EntryManager::class);
        $links = fn (int $count) => implode('', array_map(fn (int $n) => "<p><a href=\"https://another.test/{$n}\">Read</a></p>", range(1, $count)));
        $within = $entries->create($this->pages, ['slug' => 'within', 'title' => 'Within', 'published' => 1, 'body' => $links(20)]);
        $over = $entries->create($this->pages, ['slug' => 'over', 'title' => 'Over', 'published' => 1, 'body' => $links(21)]);
        $this->drain();

        // The form of an entry stays quiet. An app is told, so it doesn't call the page fine.
        $this->assertSame([], $this->problems($over));

        $this->freezeTime();
        $app = app(PageCheckForApps::class);
        $this->assertSame(['Not every link on this page was followed, so check the others by hand.'], $app->problems($this->pages, $over));
        $this->assertSame([], $app->problems($this->pages, $within));
    }

    public function test_more_links_ask_no_more_about_the_models()
    {
        $entries = app(EntryManager::class);
        $write = fn (string $slug, string $body) => $entries->create($this->pages, ['slug' => $slug, 'title' => $slug, 'published' => 1, 'body' => $body]);
        $links = fn (int $count) => implode('', array_map(fn (int $n) => "<p><a href=\"/target-{$n}\">Read</a></p>", range(1, $count)));

        foreach (range(1, 5) as $number) {
            $write("target-{$number}", '<p>Here.</p>');
        }

        $one = $write('one', $links(1));
        $five = $write('five', $links(5));
        $this->drain();

        $selects = fn () => (int) app(StarDustService::class)->engine()->pdo()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
        $asked = function (int $entry) use ($selects) {
            $before = $selects();
            $laravel = $this->queries($entry);

            return [$laravel, $selects() - $before];
        };

        // The first request of a test reads things that are then held, so it isn't counted.
        $asked($one);
        [$laravelForOne, $stardustForOne] = $asked($one);
        [$laravelForFive, $stardustForFive] = $asked($five);

        $this->assertSame($laravelForOne, $laravelForFive);
        // For each of the four further links StarDust looks at its schema version, searches and reads.
        $this->assertSame(4 * 3, $stardustForFive - $stardustForOne);
    }

    public function test_a_setting_changed_between_two_checks_is_seen_at_once()
    {
        $entries = app(EntryManager::class);
        $entries->create($this->pages, ['slug' => 'secret', 'title' => 'Secret', 'published' => 0]);
        $page = $entries->create($this->pages, ['slug' => 'mine', 'title' => 'Mine', 'published' => 1, 'body' => '<p><a href="/secret">Read</a></p>']);
        $this->drain();

        // One object for every check, so anything it held on to would show.
        $check = app(PageCheckForApps::class);
        $reported = ['The link /secret leads to no page that visitors can open.'];
        $settings = $this->site->settings;

        $this->assertSame($reported, $check->problems($this->pages, $page));

        $everything = $settings;
        $everything['public_access']['models'][0]['published_field'] = null;
        $this->site->update(['settings' => $everything]);
        $this->assertSame([], $check->problems($this->pages, $page));

        $this->site->update(['settings' => $settings]);
        $this->assertSame($reported, $check->problems($this->pages, $page));
    }

    /**
     * How many queries Laravel runs to open the form of an entry.
     */
    private function queries(int $entry): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->problems($entry);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    /**
     * What the form of the entry is given to say.
     *
     * @return list<string>
     */
    private function problems(int $entry): array
    {
        $found = [];
        $path = route('admin.models.entries.edit', ['model' => $this->pages, 'entry' => $entry], absolute: false);

        // The clock stands still, so a slow machine follows as many links as a fast one.
        $this->freezeTime();
        $this->get('http://'.$this->site->domains[0].$path)->assertOk()->assertInertia(function (Assert $page) use (&$found) {
            $found = $page->toArray()['props']['hookSlots']['entry_form'][0]['props']['problems'];
        });
        $this->travelBack();

        return $found;
    }

    private function file(string $name, string $mime, ?string $alt = null): File
    {
        return File::create([
            'folder' => '', 'original_name' => $name, 'path' => 'tests/'.Str::random(8).'-'.$name, 'mime' => $mime,
            'size' => 1, 'sha256' => hash('sha256', $name), 'alt' => $alt,
        ]);
    }
}
