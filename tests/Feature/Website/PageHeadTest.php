<?php

namespace Tests\Feature\Website;

use App\Entries\HtmlCleaner;
use App\Files\FileStore;
use App\Models\Site;
use App\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\Frontend\FrontendMatch;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\PageHead;
use Modules\Frontend\PresentedEntry;
use Modules\Frontend\PresentedFile;
use Tests\Concerns\FakeUploads;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The tags a page gives search engines and link previews. Entries are built by
 * hand, so nothing here needs StarDust.
 */
class PageHeadTest extends TestCase
{
    use FakeUploads, RefreshDatabase, WithWebsiteModule;

    private const PHOTO = '0b4a3d4e-7f1b-4c47-9f6e-1c2d3e4f5a01';

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();
        config(['app.url' => 'http://other.test']);
        // A visitor who came by the site's second domain.
        $this->app->instance('request', Request::create('http://www.toko.test/'));

        $this->site = Site::create(['name' => 'Toko Roti', 'domains' => ['toko.test', 'www.toko.test'], 'locale' => 'id_ID']);
        app(CurrentSite::class)->set($this->site);
    }

    public function test_an_article_is_described_by_what_the_entry_holds()
    {
        $page = $this->page($this->entry([
            'body' => $this->field('rich_text', '<h2>Our oven</h2><p>It bakes <b>fast</b>.</p>'),
            'photo' => $this->field('file', self::PHOTO),
        ]));
        $head = (string) $page['head'];

        $this->assertSame('New oven | Toko Roti', $page['title']);
        $this->assertSame('Our oven It bakes fast.', $page['description']);
        $this->assertSame('http://toko.test/blog/oven', $page['url']);

        foreach ([
            '<title>New oven | Toko Roti</title>',
            '<meta name="description" content="Our oven It bakes fast.">',
            '<link rel="canonical" href="http://toko.test/blog/oven">',
            '<meta property="og:type" content="article">',
            '<meta property="og:site_name" content="Toko Roti">',
            '<meta property="og:title" content="New oven">',
            '<meta property="og:locale" content="id_ID">',
            '<meta property="og:image" content="http://toko.test/files/x/oven.jpg?width=1600">',
            '<meta property="og:image:width" content="1600">',
            '<meta property="og:image:height" content="800">',
            '<meta property="og:image:alt" content="The oven">',
            '<meta property="article:modified_time" content="2026-12-02T08:00:00+00:00">',
            '<meta name="twitter:card" content="summary_large_image">',
        ] as $tag) {
            $this->assertStringContainsString($tag, $head);
        }

        [$site, $article, $trail] = $this->facts($head);

        $this->assertSame(['WebSite', 'Toko Roti', 'http://toko.test/'], [$site['@type'], $site['name'], $site['url']]);
        $this->assertSame([
            '@type' => 'Article',
            'headline' => 'New oven',
            'url' => 'http://toko.test/blog/oven',
            'mainEntityOfPage' => 'http://toko.test/blog/oven',
            'description' => 'Our oven It bakes fast.',
            'image' => 'http://toko.test/files/x/oven.jpg?width=1600',
            'dateCreated' => '2026-12-01T08:00:00+00:00',
            'dateModified' => '2026-12-02T08:00:00+00:00',
            'inLanguage' => 'id-ID',
            'isPartOf' => ['@id' => 'http://toko.test/#website'],
        ], $article);
        $this->assertSame(['Toko Roti', 'Blog', 'New oven'], array_column($trail['itemListElement'], 'name'));
    }

    public function test_what_a_person_typed_can_not_leave_its_tag()
    {
        $evil = '"><script>alert(1)</script></script><!--';
        $this->site->update(['name' => $evil, 'settings' => ['frontend' => ['description' => $evil]]]);

        $head = (string) $this->page($this->entry(['summary' => $this->field('textarea', $evil)], title: $evil))['head'];

        $this->assertSame(1, substr_count($head, '<script'));
        $this->assertSame(1, substr_count($head, '</script>'));
        $this->assertStringNotContainsString('<!--', $head);
        $this->assertSame($evil, $this->facts($head)[1]['name'] ?? $this->facts($head)[1]['headline']);
    }

    public function test_the_chosen_fields_win_and_an_empty_one_falls_back()
    {
        $fields = [
            'intro' => $this->field('textarea', 'The long text.'),
            'summary' => $this->field('text', 'Chosen words.'),
            'logo' => $this->field('file', 'aaaaaaaa-7f1b-4c47-9f6e-1c2d3e4f5a01'),
            'photo' => $this->field('file', self::PHOTO),
        ];

        $entry = $this->entry($fields, describedBy: 'summary', picturedBy: 'photo');
        $this->assertSame('Chosen words.', $entry->description());
        $this->assertSame('oven.jpg', $entry->picture()?->name);

        $fields['summary']['value'] = '';
        $fields['photo']['value'] = null;
        $entry = $this->entry($fields, describedBy: 'summary', picturedBy: 'photo');
        $this->assertSame('The long text.', $entry->description());
        $this->assertSame('logo.svg', $entry->picture()?->name);

        // No app draws an SVG in a link preview.
        $this->assertStringNotContainsString('og:image', (string) $this->page($entry)['head']);
    }

    public function test_a_picture_in_the_text_stands_in_and_a_script_in_it_does_not()
    {
        $script = '<p>Hello</p><img src="javascript:alert(1)">';

        $entry = $this->entry(['body' => $this->field('rich_text', '<p>Hello</p><img src="/files/x/cat%20one.png?a=1&amp;b=2" alt="A &quot;cat&quot;">')]);
        $this->assertSame(['/files/x/cat%20one.png?a=1&b=2', 'A "cat"'], [$entry->picture()?->url, $entry->picture()?->alt]);
        $this->assertStringContainsString('<meta property="og:image" content="http://toko.test/files/x/cat%20one.png?a=1&amp;b=2">', (string) $this->page($entry)['head']);

        $this->assertStringNotContainsString('javascript', (string) $this->page($this->entry(['body' => $this->field('rich_text', $script)]))['head']);
    }

    public function test_a_long_text_is_cut_on_a_whole_word()
    {
        $description = $this->entry(['body' => $this->field('textarea', str_repeat('bread, ', 40))])->description();

        $this->assertLessThanOrEqual(160, mb_strlen($description));
        $this->assertStringEndsWith('bread…', $description);
        $this->assertSame(160, mb_strlen($this->entry(['body' => $this->field('textarea', str_repeat('面', 300))])->description()));
    }

    public function test_the_home_page_a_list_and_a_page_that_is_not_there()
    {
        $this->site->update(['settings' => ['frontend' => ['description' => 'A family bakery.']]]);
        $entry = $this->entry(['body' => $this->field('rich_text', '<p>Welcome!</p>')]);
        $head = app(PageHead::class);

        $home = $head->page(new FrontendMatch(FrontendMatch::HOME, $this->route()), $entry);
        $this->assertSame(['Toko Roti', 'A family bakery.', 'http://toko.test/'], [$home['title'], $home['description'], $home['url']]);
        $this->assertSame(['WebSite'], array_column($this->facts((string) $home['head']), '@type'));
        $this->assertStringContainsString('<meta property="og:type" content="website">', (string) $home['head']);

        $list = $head->page(new FrontendMatch(FrontendMatch::LIST, $this->route()), entries: [$entry, $entry]);
        $this->assertSame(['Blog | Toko Roti', 'New oven, New oven', 'http://toko.test/blog'], [$list['title'], $list['description'], $list['url']]);
        $this->assertSame(['WebSite', 'CollectionPage'], array_column($this->facts((string) $list['head']), '@type'));

        $missing = $head->page(FrontendMatch::none());
        $this->assertMatchesRegularExpression('~^<title>Page not found \| Toko Roti</title>\s*<link rel="icon" type="image/svg\+xml" href="data:image/svg\+xml,[^"<>]+">$~', (string) $missing['head']);
    }

    public function test_an_entry_of_a_list_in_another_order_is_no_article()
    {
        $prices = new FrontendRoute(1, 'blog', 'slug', 'title', true, null, 'Blog', orderField: 'price');
        $entry = $this->entry(['body' => $this->field('rich_text', '<p>Dense.</p>')]);

        $head = app(PageHead::class)->page(new FrontendMatch(FrontendMatch::ENTRY, $prices), $entry);

        $this->assertStringContainsString('<meta property="og:type" content="website">', (string) $head['head']);
    }

    public function test_the_address_is_on_the_main_domain_and_secure_when_the_install_is()
    {
        config(['app.url' => 'https://toko.test']);

        $this->assertSame('https://toko.test/blog/oven', $this->page($this->entry())['url']);

        // Without a domain of its own a site answers for the one it was asked on.
        $this->site->update(['domains' => []]);
        $this->assertSame(url('/blog/oven'), $this->page($this->entry())['url']);
    }

    public function test_the_tab_icon_is_a_logo_that_is_nearly_square()
    {
        Storage::fake('files');
        $logo = app(FileStore::class)->store($this->png('logo.png'), '');
        $this->site->update(['settings' => ['frontend' => ['logo' => $logo->uuid]]]);
        $head = fn () => (string) $this->page($this->entry())['head'];

        foreach ([[200, 200], [200, 160], [160, 200]] as [$width, $height]) {
            $logo->forceFill(['width' => $width, 'height' => $height])->save();

            $this->assertStringContainsString('<link rel="icon" href="'.e($logo->url()).'">', $head(), "{$width} by {$height}");
        }

        // A wide one would be a smear on a tab, and a size nobody knows may be wide.
        foreach ([[300, 100], [201, 160], [null, null]] as [$width, $height]) {
            $logo->forceFill(['width' => $width, 'height' => $height])->save();

            $this->assertStringContainsString('<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,', $head(), "{$width} by {$height}");
        }
    }

    public function test_without_a_logo_the_tab_icon_is_the_first_letter_on_the_sites_color()
    {
        $this->assertStringContainsString('fill="#0b5c6b"', $this->icon());
        $this->assertStringContainsString('fill="#ffffff">T</text>', $this->icon());

        $this->site->update(['name' => ' éclair', 'settings' => ['frontend' => ['color' => '#ffd400']]]);

        $this->assertStringContainsString('fill="#ffd400"', $this->icon());
        // White can't be read on yellow.
        $this->assertStringContainsString('fill="#1a1d1f">É</text>', $this->icon());

        $this->site->update(['name' => '<b> "Roti"']);

        $this->assertStringContainsString('>B</text>', $this->icon());
        $this->assertStringNotContainsString('&lt;', $this->icon());

        $this->site->update(['name' => '<?!>']);

        $this->assertStringNotContainsString('<text', $this->icon());
        $this->assertStringContainsString('<rect', $this->icon());
    }

    /**
     * The drawing named as the tab icon, as the browser reads it.
     */
    private function icon(): string
    {
        $head = (string) $this->page($this->entry())['head'];
        $this->assertSame(1, preg_match('~<link rel="icon" type="image/svg\+xml" href="data:image/svg\+xml,([^"<>]+)">~', $head, $found));
        $svg = rawurldecode($found[1]);
        $this->assertNotFalse(simplexml_load_string($svg), $svg);

        return $svg;
    }

    /**
     * @return array<string, mixed>
     */
    private function page(PresentedEntry $entry): array
    {
        return app(PageHead::class)->page(new FrontendMatch(FrontendMatch::ENTRY, $this->route()), $entry);
    }

    private function route(): FrontendRoute
    {
        return new FrontendRoute(1, 'blog', 'slug', 'title', true, null, 'Blog');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function facts(string $head): array
    {
        $this->assertSame(1, preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $head, $found));

        return json_decode($found[1], true, flags: JSON_THROW_ON_ERROR)['@graph'];
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     */
    private function entry(array $fields = [], string $title = 'New oven', ?string $describedBy = null, ?string $picturedBy = null): PresentedEntry
    {
        return new PresentedEntry(
            id: 1,
            url: url('blog/oven'),
            title: $title,
            createdAt: CarbonImmutable::parse('2026-12-01 08:00:00', 'UTC'),
            fields: $fields,
            cleaner: new HtmlCleaner,
            files: [
                self::PHOTO => new PresentedFile(url('files/x/oven.jpg'), 'oven.jpg', 'image/jpeg', 'The oven', url('files/x/oven.jpg').'?width=400 400w, '.url('files/x/oven.jpg').'?width=1600 1600w', 3200, 1600),
                'aaaaaaaa-7f1b-4c47-9f6e-1c2d3e4f5a01' => new PresentedFile(url('files/y/logo.svg'), 'logo.svg', 'image/svg+xml'),
            ],
            changedAt: CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'),
            describedBy: $describedBy,
            picturedBy: $picturedBy,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function field(string $type, mixed $value): array
    {
        return ['label' => 'Label', 'type' => $type, 'value' => $value, 'labels' => []];
    }
}
