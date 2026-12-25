<?php

namespace Tests\Feature\Website;

use App\Blocks\Core\HeroBlock;
use App\Files\File;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\Site;
use App\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Modules\Frontend\EntryPresenter;
use Modules\Frontend\FrontendMatch;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\PageRenderer;
use Modules\Frontend\ThemeManager;
use StarDust\Read\Entry;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * A page made of blocks as a visitor gets it. The model and the entry are made
 * by hand, so nothing is asked of StarDust.
 */
class BlocksPageTest extends TestCase
{
    use RefreshDatabase;
    use WithWebsiteModule;

    private SchemaModel $model;

    private FrontendRoute $route;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();
        app(CurrentSite::class)->set(Site::findOrFail(config('starsystem.default_site')));

        $fields = collect([['slug', 'text'], ['title', 'text'], ['content', 'blocks']])->map(fn (array $field) => (new SchemaField)->forceFill([
            'id' => (string) Str::uuid(), 'key' => $field[0], 'label' => ucfirst($field[0]), 'type' => $field[1], 'settings' => [],
        ]));
        $this->model = (new SchemaModel)->forceFill(['id' => 7, 'slug' => 'pages', 'label' => 'Pages'])->setRelation('fields', $fields->values());
        $this->route = new FrontendRoute(7, '', $fields[0]->id, $fields[1]->id, false, null, 'Pages');
    }

    public function test_the_blocks_are_drawn_in_order_with_their_ids()
    {
        $photo = $this->file('oven.jpg', 'image/jpeg');
        $html = $this->page([
            ['id' => 'aaaaaaaa', 'type' => 'hero', 'data' => ['title' => 'Open <script>alert(1)</script>', 'text' => "First.\n\nSecond.", 'picture' => $photo->uuid, 'button_text' => 'Visit us', 'button_link' => '/contact']],
            ['id' => 'bbbbbbbb', 'type' => 'text', 'data' => ['body' => '<h2>Hours</h2><p onclick="x()">From Monday.</p>']],
            ['id' => 'cccccccc', 'type' => 'shop.product', 'data' => ['title' => 'Never shown']],
            ['id' => 'dddddddd', 'type' => 'gallery', 'data' => ['pictures' => [$photo->uuid], 'caption' => 'The oven']],
            ['id' => 'eeeeeeee', 'type' => 'picture', 'data' => ['picture' => (string) Str::uuid(), 'caption' => 'Gone']],
        ]);

        $this->assertSame(1, substr_count($html, '<h1>'));
        $this->assertStringContainsString('<h1>Open &lt;script&gt;alert(1)&lt;/script&gt;</h1>', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('Never shown', $html);
        // A picture that is gone leaves no box behind.
        $this->assertStringNotContainsString('block-eeeeeeee', $html);
        $this->assertStringContainsString('<a class="block-button" href="/contact">Visit us</a>', $html);
        $this->assertStringContainsString('<p class="multiline">Second.</p>', $html);
        $this->assertStringContainsString('<figcaption>The oven</figcaption>', $html);
        $this->assertStringContainsString('<meta name="description" content="First. Second.">', $html);
        $this->assertStringContainsString('<meta property="og:image"', $html);

        $positions = array_map(fn (string $id) => strpos($html, "id=\"block-{$id}\""), ['aaaaaaaa', 'bbbbbbbb', 'dddddddd']);
        $this->assertSame($positions, collect($positions)->sort()->values()->all());
        $this->assertStringContainsString('class="block block--hero"', $html);
        // The picture at the top isn't put off.
        $this->assertSame(1, substr_count($html, 'loading="lazy"'));
    }

    public function test_the_words_on_a_button_are_no_description()
    {
        $html = $this->page([
            ['id' => 'aaaaaaaa', 'type' => 'hero', 'data' => ['title' => 'Open again', 'button_text' => 'Visit us', 'button_link' => '/contact']],
            ['id' => 'bbbbbbbb', 'type' => 'text', 'data' => ['body' => '<p>We bake at six.</p>']],
        ]);

        $this->assertStringContainsString('<meta name="description" content="We bake at six.">', $html);
    }

    public function test_the_address_of_a_list_is_no_word_of_the_page()
    {
        $match = $this->match([
            ['id' => 'aaaaaaaa', 'type' => 'frontend.newest', 'data' => ['title' => 'Latest', 'list' => 'news']],
            ['id' => 'bbbbbbbb', 'type' => 'text', 'data' => ['body' => '<p>We bake at six.</p>']],
        ]);

        $entry = app(EntryPresenter::class)->present($match->entry, $this->model, $this->route);

        $this->assertSame('Latest We bake at six.', $entry->text('content'));
    }

    public function test_a_button_with_no_words_is_on_neither_the_page_nor_the_markdown()
    {
        $blocks = [['id' => 'aaaaaaaa', 'type' => 'hero', 'data' => ['title' => 'Open again', 'button_link' => '/contact']]];

        $this->assertStringNotContainsString('block-button', $this->page($blocks));
        $this->assertStringNotContainsString(url('contact'), app(PageRenderer::class)->markdown($this->match($blocks)));

        // The form says what the two values are for.
        $help = collect((new HeroBlock)->fields())->pluck('help', 'key');
        $this->assertNotNull($help['button_text']);
        $this->assertNotNull($help['button_link']);
    }

    public function test_a_long_text_describes_the_page_before_a_heading_or_a_caption()
    {
        $photo = $this->file('oven.jpg', 'image/jpeg');
        $html = $this->page([
            ['id' => 'aaaaaaaa', 'type' => 'hero', 'data' => ['title' => 'Open again']],
            ['id' => 'bbbbbbbb', 'type' => 'picture_text', 'data' => ['picture' => $photo->uuid, 'title' => 'Our oven', 'text' => '<p>Built in 1998.</p>']],
        ]);

        $this->assertStringContainsString('<meta name="description" content="Built in 1998.">', $html);

        $html = $this->page([['id' => 'cccccccc', 'type' => 'picture', 'data' => ['picture' => $photo->uuid, 'caption' => 'The shop']]]);

        $this->assertStringContainsString('<meta name="description" content="The shop">', $html);
    }

    public function test_a_picture_inside_a_text_stands_for_the_page()
    {
        $html = $this->page([
            ['id' => 'aaaaaaaa', 'type' => 'text', 'data' => ['body' => '<p>Our oven.</p><p><img src="/files/abc/oven.png" alt="The oven"></p>']],
        ]);

        $this->assertMatchesRegularExpression('~<meta property="og:image" content="[^"]*/files/abc/oven\.png">~', $html);
    }

    public function test_an_address_that_could_run_a_script_is_no_link_and_the_title_stays()
    {
        $html = $this->page([
            ['id' => 'bbbbbbbb', 'type' => 'text', 'data' => ['body' => '<p>Hi</p>']],
            ['id' => 'aaaaaaaa', 'type' => 'hero', 'data' => ['title' => 'Later', 'button_text' => 'Press', 'button_link' => 'javascript:alert(1)']],
        ]);

        $this->assertStringNotContainsString('javascript:', $html);
        // A hero further down has a heading of the second level under the entry's title.
        $this->assertStringContainsString('<h1>Welcome</h1>', $html);
        $this->assertStringContainsString('<h2>Later</h2>', $html);
    }

    public function test_a_link_that_calls_or_writes_works_on_the_page_and_in_the_markdown()
    {
        $website = (new SchemaField)->forceFill(['id' => (string) Str::uuid(), 'key' => 'website', 'label' => 'Website', 'type' => 'url', 'settings' => ['own_site' => true]]);
        $this->model->setRelation('fields', $this->model->fields->push($website));
        $match = $this->match(
            [['id' => 'aaaaaaaa', 'type' => 'hero', 'data' => ['title' => 'Order', 'button_text' => 'Call us', 'button_link' => 'tel:+62274123456']]],
            ['website' => 'mailto:hello@example.com'],
        );

        $html = app(PageRenderer::class)->html($match);

        $this->assertStringContainsString('<a class="block-button" href="tel:+62274123456">Call us</a>', $html);
        $this->assertStringContainsString('<a href="mailto:hello@example.com" rel="noopener">', $html);

        $markdown = app(PageRenderer::class)->markdown($match);

        $this->assertStringContainsString('[Call us](tel:+62274123456)', $markdown);
        $this->assertStringContainsString('(mailto:hello@example.com)', $markdown);
    }

    public function test_a_picture_in_a_gallery_links_to_its_file()
    {
        $described = $this->file('oven.jpg', 'image/jpeg');
        $described->update(['alt' => 'The oven']);
        $bare = $this->file('shop.jpg', 'image/jpeg');

        $html = $this->page([['id' => 'aaaaaaaa', 'type' => 'gallery', 'data' => ['pictures' => [$described->uuid, $bare->uuid]]]]);

        // The link is named by the picture's text, or by its file when it has none.
        $this->assertMatchesRegularExpression('~<a href="'.preg_quote($described->url(), '~').'">\s*<img[^>]*alt="The oven"~', $html);
        $this->assertMatchesRegularExpression('~<a href="'.preg_quote($bare->url(), '~').'" aria-label="shop\.jpg">\s*<img[^>]*alt=""~', $html);
    }

    public function test_a_theme_draws_a_type_its_own_way()
    {
        $root = sys_get_temp_dir().'/blocks-theme-'.uniqid();
        $files = new Filesystem;
        $files->copyDirectory(base_path('themes/default'), "{$root}/default");
        $files->ensureDirectoryExists("{$root}/default/views/blocks");
        $files->put("{$root}/default/views/blocks/text.blade.php", '<aside data-site="{{ $site[\'name\'] }}">{{ $block->label }}</aside>');
        $this->app->instance(ThemeManager::class, new ThemeManager($root, 'default'));

        try {
            $html = $this->page([['id' => 'bbbbbbbb', 'type' => 'text', 'data' => ['body' => '<p>Hi</p>']]]);

            $this->assertStringContainsString('<aside data-site="'.e($this->app->make(CurrentSite::class)->get()->name).'">Text</aside>', $html);
        } finally {
            View::replaceNamespace('theme', [base_path('themes/default/views')]);
            $files->deleteDirectory($root);
        }
    }

    public function test_the_markdown_holds_every_block_with_full_addresses()
    {
        $photo = $this->file('oven.jpg', 'image/jpeg');
        $markdown = app(PageRenderer::class)->markdown($this->match([
            ['id' => 'aaaaaaaa', 'type' => 'hero', 'data' => ['title' => 'Open again', 'picture' => $photo->uuid, 'button_text' => 'Visit us', 'button_link' => '/contact']],
            ['id' => 'bbbbbbbb', 'type' => 'text', 'data' => ['body' => '<p>From <strong>Monday</strong>.</p>']],
        ]));

        $this->assertStringContainsString("## Open again\n\n- ![](".url("files/{$photo->uuid}/oven.jpg").")\n\n[Visit us](".url('contact').")\n\nFrom **Monday**.", $markdown);
        $this->assertStringNotContainsString('**Content**', $markdown);
    }

    public function test_the_markdown_captions_only_pictures_that_are_there()
    {
        $photo = $this->file('oven.jpg', 'image/jpeg');
        $blocks = [
            ['id' => 'aaaaaaaa', 'type' => 'picture', 'data' => ['picture' => $photo->uuid, 'caption' => 'The shop']],
            ['id' => 'bbbbbbbb', 'type' => 'gallery', 'data' => ['pictures' => [$photo->uuid], 'caption' => 'The oven']],
        ];
        $image = '- ![]('.url("files/{$photo->uuid}/oven.jpg").')';

        $markdown = app(PageRenderer::class)->markdown($this->match($blocks));

        $this->assertStringContainsString("{$image}\n\nThe shop\n\n{$image}\n\nThe oven", $markdown);
        $this->assertStringNotContainsString('**Caption**', $markdown);

        $photo->delete();
        $this->app->forgetInstance(EntryPresenter::class);
        $markdown = app(PageRenderer::class)->markdown($this->match($blocks));

        $this->assertSame("# Welcome\n", $markdown);
    }

    public function test_a_picture_with_text_a_quote_and_a_question()
    {
        $photo = $this->file('oven.jpg', 'image/jpeg');
        $blocks = [
            ['id' => 'aaaaaaaa', 'type' => 'picture_text', 'data' => ['picture' => $photo->uuid, 'title' => 'Our oven', 'text' => '<p>Built in <strong>1998</strong>.</p>', 'side' => 'right']],
            ['id' => 'bbbbbbbb', 'type' => 'quote', 'data' => ['text' => "Best <bread>.\n\nEvery day.", 'name' => 'Sari', 'about' => 'Neighbor']],
            ['id' => 'cccccccc', 'type' => 'question', 'data' => ['question' => 'Do you deliver?', 'answer' => '<p>On Saturday.</p>']],
            ['id' => 'dddddddd', 'type' => 'picture_text', 'data' => ['picture' => $photo->uuid, 'text' => '<p>Left.</p>']],
        ];
        $html = $this->page($blocks);

        $this->assertSame(1, substr_count($html, 'picture-text--right'));
        $this->assertStringContainsString('<h2>Our oven</h2>', $html);
        $this->assertLessThan(strpos($html, '<h2>Our oven</h2>'), strpos($html, '<img'), 'The picture comes before its text on either side.');
        $this->assertStringContainsString('Best &lt;bread&gt;.', $html);
        $this->assertStringContainsString('<figcaption>Sari, Neighbor</figcaption>', $html);
        $this->assertStringContainsString('<summary>Do you deliver?</summary>', $html);
        $this->assertStringContainsString('<p>On Saturday.</p>', $html);

        $markdown = app(PageRenderer::class)->markdown($this->match($blocks));

        $this->assertStringContainsString("## Our oven\n\nBuilt in **1998**.\n\n> Best \\<bread>.\n> \n> Every day.\n\nSari, Neighbor\n\n## Do you deliver?\n\nOn Saturday.", $markdown);
        $this->assertStringNotContainsString('stands on the', $markdown);
    }

    public function test_a_picture_with_text_that_lost_its_picture_keeps_no_column_for_it()
    {
        $photo = $this->file('oven.jpg', 'image/jpeg');
        $photo->delete();
        $html = $this->page([['id' => 'aaaaaaaa', 'type' => 'picture_text', 'data' => ['picture' => $photo->uuid, 'text' => '<p>Still here.</p>', 'side' => 'right']]]);

        $this->assertStringContainsString('<p>Still here.</p>', $html);
        $this->assertStringNotContainsString('class="picture-text"', $html);
        $this->assertStringNotContainsString('picture-text--right', $html);
        $this->assertStringNotContainsString('picture-text-picture', $html);
    }

    public function test_two_fields_never_give_the_page_the_same_id()
    {
        $footnote = (new SchemaField)->forceFill(['id' => (string) Str::uuid(), 'key' => 'footnote', 'label' => 'Footnote', 'type' => 'blocks', 'settings' => []]);
        $this->model->setRelation('fields', $this->model->fields->push($footnote));

        // Every text from before its field was blocks has the same id.
        $html = app(PageRenderer::class)->html($this->match('<p>Body.</p>', ['footnote' => '<p>Note.</p>']));

        $this->assertSame(1, substr_count($html, 'id="block-imported"'));
        $this->assertSame(1, substr_count($html, 'id="block-imported-2"'));
        // The next page starts again.
        $this->assertStringContainsString('id="block-imported"', $this->page('<p>Again.</p>'));
    }

    public function test_a_hidden_block_reaches_neither_the_page_nor_anything_made_from_it()
    {
        $photo = $this->file('holiday.jpg', 'image/jpeg');
        $blocks = [
            ['id' => 'aaaaaaaa', 'type' => 'hero', 'data' => ['title' => 'Marzipan week', 'text' => 'Only marzipan.', 'picture' => $photo->uuid], 'hidden' => true],
            ['id' => 'bbbbbbbb', 'type' => 'text', 'data' => ['body' => '<p>We bake at six.</p>']],
        ];
        $html = $this->page($blocks);
        $markdown = app(PageRenderer::class)->markdown($this->match($blocks));

        $this->assertStringContainsString('<meta name="description" content="We bake at six.">', $html);

        foreach ([$html, $markdown] as $given) {
            $this->assertStringContainsString('We bake at six.', $given);
            $this->assertStringNotContainsStringIgnoringCase('marzipan', $given);
            $this->assertStringNotContainsString('holiday.jpg', $given);
            $this->assertStringNotContainsString('aaaaaaaa', $given);
        }

        // A theme can ask for the value itself, also of an entry in a list.
        $entry = new Entry(1, 1, 1, ['slug' => 'about', 'title' => 'Welcome', 'content' => $blocks], CarbonImmutable::parse('2026-10-22'), null);
        $presenter = app(EntryPresenter::class);

        foreach ([$presenter->present($entry, $this->model, $this->route), $presenter->outline($entry, $this->model, $this->route)] as $page) {
            $this->assertSame(['bbbbbbbb'], array_column($page->raw('content'), 'id'));
            $this->assertStringNotContainsStringIgnoringCase('marzipan', json_encode([$page->fields(), $page->raw('content'), $page->text('content'), $page->description()]));
        }

        // With every block hidden the field has nothing to show.
        $hidden = new Entry(1, 1, 1, ['slug' => 'about', 'title' => 'Welcome', 'content' => [$blocks[0]]], CarbonImmutable::parse('2026-10-22'), null);
        $page = $presenter->present($hidden, $this->model, $this->route);

        $this->assertFalse($page->has('content'));
        $this->assertNull($page->picture());
    }

    /**
     * @param  list<array<string, mixed>>|string  $blocks
     * @param  array<string, mixed>  $more
     */
    private function match(array|string $blocks, array $more = []): FrontendMatch
    {
        $entry = new Entry(1, $this->model->tenant_id ?? 1, 1, ['slug' => 'about', 'title' => 'Welcome', 'content' => $blocks, ...$more], CarbonImmutable::parse('2026-10-22'), null);

        return new FrontendMatch(FrontendMatch::ENTRY, $this->route, $this->model, $entry, routes: [$this->route]);
    }

    /**
     * @param  list<array<string, mixed>>|string  $blocks
     */
    private function page(array|string $blocks): string
    {
        $this->app->forgetInstance(EntryPresenter::class);

        return app(PageRenderer::class)->html($this->match($blocks));
    }

    private function file(string $name, string $mime): File
    {
        return File::create([
            'folder' => '', 'original_name' => $name, 'path' => 'tests/'.Str::random(8).'-'.$name, 'mime' => $mime,
            'size' => 1, 'sha256' => hash('sha256', $name),
        ]);
    }
}
