<?php

namespace Tests\Feature\Website;

use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\Sitemap;
use Modules\Frontend\ThemeManager;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The public pages of a site that publishes two models, as a visitor
 * reaches them. It is one scenario, because a StarDust test costs set-up
 * and a drain however small. Requests go through the test site's own
 * domain, as in EntryControllerTest.
 */
class FrontendPagesTest extends TestCase
{
    use CrossSite, RefreshDatabase, UsesStarDust, WithWebsiteModule;

    private string $themes;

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

    public function test_the_site_shows_its_published_entries_and_nothing_else()
    {
        config(['starsystem.multisite' => true]);

        $this->useThemeWithTemplates();

        $pages = $this->model('pages');
        $posts = $this->model('posts');
        $entries = app(EntryManager::class);

        $entries->create($pages, ['slug' => 'home', 'title' => 'Welcome', 'body' => '<p>Home text</p>']);
        $entries->create($pages, ['slug' => 'about', 'title' => 'About us', 'body' => '<p onclick="steal()">We are <strong>small</strong>.</p><script>alert("rich")</script>']);
        $old = $entries->create($pages, ['slug' => 'old', 'title' => 'Old page', 'body' => '<p>Old text</p>']);
        $entries->create($posts, ['slug' => 'hello', 'title' => 'Hello post', 'published' => 1, 'body' => '<p>Post text</p>']);
        $entries->create($posts, ['slug' => 'draft', 'title' => 'Draft post', 'published' => 0, 'body' => '<p>Draft text</p>']);
        $gone = $entries->create($posts, ['slug' => 'gone', 'title' => 'Gone post', 'published' => 1, 'body' => '<p>Gone text</p>']);

        foreach (range(1, 12) as $n) {
            $entries->create($posts, ['slug' => sprintf('post-%02d', $n), 'title' => "Post {$n}", 'published' => 1, 'body' => '']);
        }

        $this->drain();

        $entries->trash($pages, $entries->get($pages, $old));
        $entries->trash($posts, $entries->get($posts, $gone));

        $this->store([
            $this->row($pages, ['path' => '', 'home_slug' => 'home', 'label' => 'Pages']),
            $this->row($posts, ['path' => 'blog', 'list' => true, 'published_field' => $this->field($posts, 'published'), 'label' => 'Journal']),
        ]);

        $site = $this->site->name;

        // The home page is the entry named as the home page.
        $home = $this->visit('/');
        $home->assertOk()->assertSee('<h1>Welcome</h1>', false)->assertSee('Home text', false);
        $home->assertSee('<title>'.$site.'</title>', false);
        $home->assertSee('<a href="'.$this->address('/').'" aria-current="page">Home</a>', false);
        $home->assertSee('<a href="'.$this->address('/blog').'">Journal</a>', false);
        $this->assertSame([], $home->headers->getCookies());

        // A model at the root address is reached by slug, and its rich text is cleaned.
        $about = $this->visit('/about');
        $about->assertOk()->assertSee('<h1>About us</h1>', false)->assertSee('<title>About us | '.$site.'</title>', false);
        $about->assertSee('<p>We are <strong>small</strong>.</p>', false);
        $about->assertDontSee('<script>', false)->assertDontSee('alert("rich")', false)->assertDontSee('onclick', false);
        $about->assertSee('<link rel="canonical" href="'.$this->address('/about').'">', false);

        // A model at an address is reached under it, and may have a template of its own.
        // The box that published it is not part of the page.
        $this->visit('/blog/hello')->assertOk()->assertSee('POSTS ENTRY', false)->assertSee('<h1>Hello post</h1>', false)->assertSee('Post text', false)->assertDontSee('Published');

        // The list shows published entries, a page at a time.
        $list = $this->visit('/blog');
        $list->assertOk()->assertSee('POSTS LIST Journal', false)->assertSee('<a class="post-link" href="'.$this->address('/blog/post-12').'">Post 12</a>', false);
        $list->assertSee('<a href="'.$this->address('/blog').'" aria-current="page">Journal</a>', false);
        $list->assertDontSee('Draft post')->assertDontSee('Gone post');
        $this->assertSame(12, substr_count($list->getContent(), 'class="post-link"'));

        preg_match('~href="([^"]*/blog\?after=[^"]+)" rel="next"~', $list->getContent(), $next);
        $this->assertNotEmpty($next, 'The first page links to the next one.');

        // It names itself as the original, and keeps nothing else a visitor added.
        $after = (string) parse_url(html_entity_decode($next[1]), PHP_URL_QUERY);
        $second = $this->get(html_entity_decode($next[1]).'&ref=card');
        $second->assertSee('<link rel="canonical" href="'.$this->address('/blog').'?'.$after.'">', false)
            ->assertSee('<meta property="og:url" content="'.$this->address('/blog').'?'.$after.'">', false)
            ->assertSee('<link rel="alternate" type="text/markdown" href="'.$this->address('/blog.md').'?'.$after.'">', false)
            ->assertDontSee('ref=card', false);
        $this->visit('/blog.md?'.$after)->assertOk()->assertHeader('Link', '<'.$this->address('/blog').'?'.$after.'>; rel="canonical"');
        // A made-up mark gives the first page, which is what it says it is.
        $this->visit('/blog?after=nonsense')->assertSee('<link rel="canonical" href="'.$this->address('/blog').'">', false);
        $second->assertOk()->assertSee('Hello post')->assertDontSee('Post 12');
        $this->assertSame(1, substr_count($second->getContent(), 'class="post-link"'));
        $this->assertStringNotContainsString('rel="next"', $second->getContent());

        // Nothing that is trashed, unpublished or unknown is found, and each says so with a 404.
        foreach (['/old', '/blog/gone', '/blog/draft', '/nothing', '/blog/nothing'] as $path) {
            $this->visit($path)->assertNotFound()->assertSee('Page not found')->assertDontSee('Old text')->assertDontSee('Draft text')->assertDontSee('Gone text');
        }

        // The name of a published entry at another address leads to it.
        foreach (['/hello', '/blog/Hello'] as $path) {
            $this->visit($path)->assertStatus(301)->assertHeader('Location', $this->address('/blog/hello'));
        }

        // Every page is there as Markdown too, and names the page as the original.
        $markdown = $this->visit('/about.md')->assertOk()->assertHeader('Content-Type', 'text/markdown; charset=UTF-8');
        $markdown->assertHeader('Link', '<'.$this->address('/about').'>; rel="canonical"');
        $this->assertSame("# About us\n\nWe are **small**.\n", $markdown->getContent());
        $this->assertSame("# Welcome\n\nHome text\n", $this->visit('/index.md')->assertOk()->getContent());
        $this->assertSame("# Hello post\n\nPost text\n", $this->visit('/blog/hello.md')->assertOk()->getContent());
        $about->assertSee('<link rel="alternate" type="text/markdown" href="'.$this->address('/about.md').'">', false)->assertHeader('Vary', 'Accept');
        $this->assertStringContainsString('[Post 12]('.$this->address('/blog/post-12.md').'), ', $this->visit('/blog.md')->assertOk()->assertDontSee('Draft post')->getContent());

        // A reader that prefers it gets it at the page's own address, and a browser never does.
        $this->get($this->address('/about'), ['Accept' => 'text/markdown, text/html, */*'])->assertHeader('Content-Type', 'text/markdown; charset=UTF-8');
        $this->get($this->address('/about'), ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8'])->assertSee('<!DOCTYPE html>', false);

        foreach (['/old.md', '/blog/gone.md', '/blog/draft.md', '/nothing.md', '/.md', '/about.md.md'] as $path) {
            $this->visit($path)->assertNotFound()->assertDontSee('Old')->assertDontSee('Draft')->assertDontSee('Gone');
        }

        // The table of contents holds public entries alone.
        $llms = $this->visit('/llms.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->getContent();
        $this->assertStringStartsWith("# {$site}\n\n## Pages\n\n", $llms);
        $this->assertStringContainsString("- [About us]({$this->address('/about.md')})\n- [Welcome]({$this->address('/')}/index.md)\n\n## Journal\n\n- [Post 12]", $llms);
        $this->assertStringContainsString("- [Hello post]({$this->address('/blog/hello.md')})\n", $llms);
        $this->assertStringNotContainsString('Draft', $llms);
        $this->assertStringNotContainsString('Gone', $llms);
        $this->assertStringNotContainsString('Old', $llms);

        // The sitemap names a file for each address, and those hold public entries alone.
        $this->assertStringEndsWith("\nSitemap: {$this->address('/sitemap.xml')}\n", $this->visit('/robots.txt')->getContent());
        $this->assertSame(['/sitemap.main.xml', '/sitemap.1.xml', '/sitemap.blog.1.xml'], $this->locations('/sitemap.xml'));
        $this->assertSame(['/', '/blog'], $this->locations('/sitemap.main.xml'));
        $this->assertSame(['/about'], $this->locations('/sitemap.1.xml'));
        $listed = $this->locations('/sitemap.blog.1.xml');
        $this->assertSame(['/blog/hello', '/blog/post-01', '/blog/post-12', 13], [$listed[0], $listed[1], $listed[12], count($listed)]);

        foreach (['/sitemap.2.xml', '/sitemap.blog.2.xml', '/sitemap.blog.0.xml', '/sitemap.blog.xml', '/sitemap.posts.1.xml'] as $path) {
            $this->visit($path)->assertNotFound();
        }

        // A large address is divided over files, and together they hold the same entries.
        Cache::forget("frontend:sitemap:{$this->site->id}:divided");
        app(Sitemap::class)->divide(5);
        $this->assertSame(['/sitemap.main.xml', '/sitemap.1.xml', '/sitemap.blog.1.xml', '/sitemap.blog.2.xml', '/sitemap.blog.3.xml'], $this->locations('/sitemap.xml'));
        $files = array_map(fn (int $n) => $this->locations("/sitemap.blog.{$n}.xml"), [1, 2, 3]);
        $this->assertSame([5, 5, 3], array_map(count(...), $files));
        $this->assertSame($listed, array_merge(...$files));

        // A mark that StarDust refuses costs one answer, and the next is whole again.
        Cache::put("frontend:sitemap:{$this->site->id}:{$posts->id}", [['cursor' => 'nonsense', 'last' => PHP_INT_MAX]]);
        $this->visit('/sitemap.blog.2.xml')->assertNotFound();
        $this->assertSame($listed, $this->locations('/sitemap.blog.1.xml'));

        // Kept out of search, the site has no sitemap at all.
        $settings = $this->site->settings;
        $this->site->update(['settings' => [...$settings, 'frontend' => [...$settings['frontend'], 'search' => false]]]);
        $this->visit('/sitemap.xml')->assertNotFound();
        $this->visit('/sitemap.blog.1.xml')->assertNotFound();
        $this->visit('/robots.txt')->assertOk()->assertDontSee('Sitemap');
        $this->site->update(['settings' => $settings]);

        // A model that stops being public leaves the sitemap at once.
        $this->site->update(['settings' => [...$settings, 'public_access' => ['models' => [$settings['public_access']['models'][0]]]]]);
        $this->assertSame(['/sitemap.main.xml', '/sitemap.1.xml'], $this->locations('/sitemap.xml'));
        $this->assertSame(['/'], $this->locations('/sitemap.main.xml'));
        $this->visit('/sitemap.blog.1.xml')->assertNotFound();
        $this->site->update(['settings' => $settings]);

        // Without the assistants, all that is Markdown is gone and the pages stay.
        $this->site->update(['settings' => [...$settings, 'frontend' => [...$settings['frontend'], 'assistants' => false]]]);
        $this->visit('/llms.txt')->assertNotFound();
        $this->visit('/about.md')->assertNotFound();
        $this->get($this->address('/about'), ['Accept' => 'text/markdown'])->assertOk()->assertSee('<!DOCTYPE html>', false)->assertDontSee('text/markdown', false);
        $this->site->update(['settings' => $settings]);

        // Another site on this install sees none of it.
        $other = $this->makeSite(Str::lower(Str::random(12)).'.test', 'Other site');

        foreach (['/', '/about', '/blog', '/blog/hello', '/about.md', '/index.md', '/llms.txt', '/sitemap.xml', '/sitemap.main.xml', '/sitemap.blog.1.xml'] as $path) {
            $response = $this->get('http://'.$other->domains[0].$path);

            $this->assertNotContains($response->getStatusCode(), [500]);
            $response->assertDontSee('About us')->assertDontSee('Hello post')->assertDontSee('Welcome');
        }

        $this->get('http://'.$other->domains[0].'/about')->assertNotFound()->assertSee('Page not found');
        $this->get('http://'.$other->domains[0].'/')->assertOk()->assertSee('Nothing has been published here yet.');
    }

    public function test_root_pages_with_the_menu_box_ticked_are_in_the_menu()
    {
        config(['starsystem.multisite' => true]);

        $this->useThemeWithTemplates();

        $pages = $this->model('pages');
        $entries = app(EntryManager::class);
        $page = fn (string $slug, int $menu = 1, int $published = 1) => $entries->create($pages, [
            'slug' => $slug, 'title' => Str::headline($slug), 'published' => $published, 'in_menu' => $menu, 'body' => '<p>Text</p>',
        ]);

        $page('home');
        $page('contact');
        $page('secret', published: 0);
        $page('unlisted', menu: 0);

        foreach (range(1, 8) as $n) {
            $page("page-{$n}");
        }

        $this->drain();

        $this->store([$this->row($pages, [
            'path' => '', 'home_slug' => 'home', 'label' => 'Pages',
            'published_field' => $this->field($pages, 'published'),
            'menu_field' => $this->field($pages, 'in_menu'),
        ])]);

        // Home once, then eight ticked pages oldest first. The ninth and the unticked and unpublished ones stay out.
        $menu = ['/' => 'Home', '/contact' => 'Contact'];

        foreach (range(1, 7) as $n) {
            $menu["/page-{$n}"] = "Page {$n}";
        }

        foreach (['/' => 200, '/contact' => 200, '/unlisted' => 200, '/nothing' => 404] as $path => $status) {
            $response = $this->visit($path)->assertStatus($status);
            preg_match('~<nav\b.*?</nav>~s', $response->getContent(), $nav);
            preg_match_all('~<a href="([^"]*)"[^>]*>([^<]*)</a>~', $nav[0], $links);

            $this->assertSame(array_map($this->address(...), array_keys($menu)), $links[1], $path);
            $this->assertSame(array_values($menu), $links[2], $path);
        }

        // The page the visitor is on is marked, and its box is not printed.
        $contact = $this->visit('/contact')->assertSee('<a href="'.$this->address('/contact').'" aria-current="page">Contact</a>', false);
        $contact->assertDontSee('In Menu');
        $this->assertSame(1, substr_count($contact->getContent(), 'aria-current="page"'));
        $this->assertSame("# Contact\n\nText\n", $this->visit('/contact.md')->getContent());
    }

    public function test_the_sitemap_names_a_section_whose_oldest_entries_have_no_address()
    {
        config(['starsystem.multisite' => true]);

        $posts = $this->model('posts');
        $entries = app(EntryManager::class);

        foreach (['First', 'Second'] as $title) {
            $entries->create($posts, ['slug' => '', 'title' => $title, 'published' => 1, 'body' => '']);
        }

        $this->drain();
        $this->store([$this->row($posts, ['path' => 'blog', 'published_field' => $this->field($posts, 'published')])]);

        $this->assertSame(['/sitemap.main.xml'], $this->locations('/sitemap.xml'));

        $entries->create($posts, ['slug' => 'hello', 'title' => 'Hello post', 'published' => 1, 'body' => '']);
        $this->drain();

        $this->assertSame(['/sitemap.main.xml', '/sitemap.blog.1.xml'], $this->locations('/sitemap.xml'));
        $this->assertSame(['/blog/hello'], $this->locations('/sitemap.blog.1.xml'));
    }

    /**
     * The addresses in a sitemap file, as paths on the site.
     *
     * @return list<string>
     */
    private function locations(string $path): array
    {
        $response = $this->visit($path)->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml);
        $paths = [];

        foreach ($xml->children() as $item) {
            $this->assertStringStartsWith($this->address('/'), (string) $item->loc);
            $paths[] = substr((string) $item->loc, strlen($this->address('/')));
        }

        return $paths;
    }

    private function visit(string $path): TestResponse
    {
        return $this->get($this->address($path));
    }

    private function address(string $path): string
    {
        return 'http://'.$this->site->domains[0].($path === '/' ? '' : $path);
    }

    /**
     * Points the front end at a temporary themes folder holding the bundled
     * theme plus templates for the posts model alone.
     */
    private function useThemeWithTemplates(): void
    {
        $this->themes = sys_get_temp_dir().DIRECTORY_SEPARATOR.'starsystem-pages-'.Str::random(10);
        File::copyDirectory(base_path('themes/default'), $this->themes.'/default');
        File::put($this->themes.'/default/views/entry-posts.blade.php', "@extends('theme::layout')\n@section('content')POSTS ENTRY @include('theme::partials.entry')@endsection");
        File::put($this->themes.'/default/views/list-posts.blade.php', "@extends('theme::layout')\n@section('content')POSTS LIST {{ \$route['label'] }}@foreach (\$entries as \$item)<a class=\"post-link\" href=\"{{ \$item->url }}\">{{ \$item->title }}</a>@endforeach @if (\$next)<a href=\"{{ \$next }}\" rel=\"next\">Older</a>@endif @endsection");

        config(['starsystem.themes.path' => $this->themes]);
        $this->app->forgetInstance(ThemeManager::class);

        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->themes));
    }

    /**
     * Writes rows into the current site's settings as they are. A row holds the
     * address and the published field, so it is stored for both.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function store(array $rows): void
    {
        $this->site->update(['settings' => [...($this->site->settings ?? []), 'frontend' => ['routes' => $rows], 'public_access' => ['models' => $rows]]]);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function row(SchemaModel $model, array $changes = []): array
    {
        return [
            ...(new FrontendRoute($model->id, 'blog', $this->field($model, 'slug'), $this->field($model, 'title'), false, null, $model->label))->toArray(),
            ...$changes,
        ];
    }

    private function field(SchemaModel $model, string $key): string
    {
        return SchemaField::query()->where('model_id', $model->id)->where('key', $key)->firstOrFail()->id;
    }

    /**
     * A model with slug (text, required, filterable), title, published
     * and in_menu (checkboxes, filterable) and body (rich text). Not drained.
     */
    private function model(string $slug): SchemaModel
    {
        $result = app(SchemaManager::class)->createModel(new ModelSchema($slug, Str::headline($slug), fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'in_menu', 'In Menu', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'rich_text'),
        ]));

        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());

        return $result->model;
    }
}
