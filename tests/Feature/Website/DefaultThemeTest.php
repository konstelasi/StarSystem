<?php

namespace Tests\Feature\Website;

use App\Entries\HtmlCleaner;
use App\Models\Site;
use App\Themes\ThemeManifest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Modules\Frontend\BlockRenderer;
use Modules\Frontend\PresentedBlock;
use Modules\Frontend\PresentedEntry;
use Modules\Frontend\PresentedFile;
use Modules\Frontend\PresentedLink;
use Modules\Frontend\Theme;
use Modules\Frontend\ThemeManager;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The bundled theme, rendered the way the front end renders any theme: its
 * views as the "theme" namespace, with the variables the contract lists.
 * Entries are built by hand, so nothing here touches the database.
 */
class DefaultThemeTest extends TestCase
{
    use RefreshDatabase, WithWebsiteModule;

    private const FILE = '0b4a3d4e-7f1b-4c47-9f6e-1c2d3e4f5a01';

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();

        View::replaceNamespace('theme', [base_path('themes/default/views')]);
    }

    public function test_the_manifest_is_valid_and_the_theme_is_found_in_the_themes_folder()
    {
        $manifest = ThemeManifest::load(base_path('themes/default'));

        $this->assertSame('Default', $manifest->name);
        $this->assertSame('1.1.1', $manifest->version);

        $manager = new ThemeManager(base_path('themes'), 'default');

        $this->assertSame([], $manager->problems());
        $this->assertSame(['default'], array_keys($manager->installed()));
        $this->assertSame('default', $manager->active(new Site(['theme' => null]))->name);
    }

    public function test_every_template_and_field_partial_the_contract_names_exists()
    {
        $theme = $this->theme();

        foreach (['layout', 'home', 'entry', 'list', '404', 'partials.entry', 'fields.default'] as $template) {
            $this->assertTrue($theme->has($template), "{$template} is missing");
        }

        foreach (['text', 'textarea', 'rich_text', 'file', 'datetime', 'url', 'email', 'select', 'radio', 'checkbox', 'checkboxes', 'relation', 'number', 'color'] as $type) {
            $this->assertTrue($theme->has('fields.'.$type), "fields.{$type} is missing");
        }
    }

    public function test_the_home_page_without_an_entry_is_the_holding_page()
    {
        $html = $this->render('home', ['entry' => null]);

        $this->assertStringContainsString('<h1>My site</h1>', $html);
        $this->assertStringContainsString('Nothing has been published here yet.', $html);
    }

    public function test_the_layout_frames_every_page()
    {
        $html = $this->render('home', ['entry' => null]);

        $this->assertStringContainsString('<html lang="en-GB">', $html);
        $this->assertStringContainsString('<title>My site</title>', $html);
        $this->assertStringContainsString('<a class="skip" href="#main">Skip to content</a>', $html);
        $this->assertStringContainsString('<main id="main">', $html);
        $this->assertStringContainsString('href="'.url('_themes/default/theme.css').'?v=1.1.1"', $html);
        $this->assertStringContainsString('<a href="https://site.test/about">About</a>', $html);
        $this->assertStringContainsString('<a href="https://site.test/blog" aria-current="page">Blog</a>', $html);
        $this->assertMatchesRegularExpression('~<footer class="site-footer">\s*<p>My site</p>~', $html);
    }

    public function test_a_language_written_right_to_left_turns_the_page()
    {
        $html = fn (string $locale) => $this->render('home', ['entry' => null, 'site' => ['name' => 'My site', 'locale' => $locale, 'url' => 'https://site.test']]);

        $this->assertStringContainsString('<html lang="ar" dir="rtl">', $html('ar'));
        $this->assertStringContainsString('<html lang="id">', $html('id'));
    }

    public function test_the_themes_own_words_follow_the_sites_language()
    {
        $site = ['name' => 'My site', 'locale' => 'id', 'url' => 'https://site.test'];

        $html = $this->render('404', ['site' => $site]);

        $this->assertStringContainsString('>Langsung ke isi</a>', $html);
        $this->assertStringContainsString('aria-label="Menu utama"', $html);
        $this->assertStringContainsString('<h1>Halaman tidak ditemukan</h1>', $html);
        $this->assertStringContainsString('Belum ada yang diterbitkan di sini.', $this->render('home', ['entry' => null, 'site' => $site]));

        // A language with no words of its own reads them in English.
        $this->assertStringContainsString('<h1>Page not found</h1>', $this->render('404', ['site' => ['locale' => 'fr'] + $site]));
    }

    public function test_the_layout_leaves_out_what_it_has_nothing_for()
    {
        $this->assertStringNotContainsString('<nav', $this->render('home', ['entry' => null, 'menu' => []]));
    }

    public function test_the_layout_escapes_what_comes_from_the_site()
    {
        $html = $this->render('home', [
            'entry' => null,
            'site' => ['name' => '<script>alert(1)</script>', 'locale' => 'en', 'url' => 'https://site.test'],
            'menu' => [['label' => '<b>x</b>', 'url' => 'https://site.test/x', 'current' => false]],
        ]);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
    }

    public function test_an_entry_page_shows_the_title_and_its_fields_in_order()
    {
        $html = $this->render('entry', ['entry' => $this->entry(), 'model' => ['slug' => 'posts', 'label' => 'Posts']]);

        $this->assertStringContainsString('<h1>Hello world</h1>', $html);
        $this->assertSame(1, substr_count($html, '<h1>'));

        $positions = array_map(fn (string $needle) => strpos($html, $needle), ['Summary', 'First paragraph', 'Posted on', 'Sunday']);
        $sorted = $positions;
        sort($sorted);

        $this->assertNotContains(false, $positions);
        $this->assertSame($sorted, $positions);
    }

    public function test_the_home_page_shows_its_entry_like_any_entry()
    {
        $html = $this->render('home', ['entry' => $this->entry()]);

        $this->assertStringContainsString('<h1>Hello world</h1>', $html);
        $this->assertStringContainsString('First paragraph', $html);
        $this->assertStringNotContainsString('Nothing has been published here yet.', $html);
    }

    public function test_the_contact_form_is_printed_under_the_entry_and_the_holding_page()
    {
        $form = new HtmlString('<section id="contact-form">Form</section>');

        foreach ([['home', ['entry' => null]], ['home', ['entry' => $this->entry()]], ['entry', ['entry' => $this->entry(), 'model' => ['slug' => 'posts', 'label' => 'Posts']]]] as [$template, $data]) {
            $this->assertStringContainsString($form->toHtml(), $this->render($template, [...$data, 'contact' => $form]));
        }
    }

    public function test_text_is_escaped_and_rich_text_has_its_scripts_removed()
    {
        $html = $this->render('entry', ['entry' => $this->entry([
            'summary' => $this->field('textarea', "<script>alert('text')</script>\nsecond line", 'Summary'),
            'body' => $this->field('rich_text', '<p onclick="x()">First paragraph</p><script>alert("rich")</script><a href="javascript:alert(1)">bad</a>', 'Body'),
        ]), 'model' => ['slug' => 'posts', 'label' => 'Posts']]);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('alert("rich")', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;text&#039;)&lt;/script&gt;', $html);
        $this->assertStringContainsString('<p>First paragraph</p>', $html);
    }

    public function test_each_kind_of_field_has_its_own_markup()
    {
        $html = $this->render('entry', ['entry' => $this->entry([
            'kind' => $this->field('select', 'b', 'Kind', ['b' => 'Beta']),
            'count' => $this->field('number', 3, 'Count'),
            'on' => $this->field('checkbox', 1, 'Featured'),
            'off' => $this->field('checkbox', 0, 'Pinned'),
            'mail' => $this->field('email', 'hi@site.test', 'Contact'),
            'site' => $this->field('url', 'https://x.test/?a=1', 'Website'),
            'hue' => $this->field('color', '#336699', 'Colour'),
            'when' => $this->field('datetime', '2026-10-22 08:00:00', 'Opens'),
            'snippet' => $this->field('code', '<b>x</b>', 'Snippet'),
            'tags' => $this->field('checkboxes', ['a', 'b'], 'Tags', ['a' => 'Alpha', 'b' => 'Beta']),
            'secret' => $this->field('hidden', 'internal', 'Secret'),
        ]), 'model' => ['slug' => 'posts', 'label' => 'Posts']]);

        $this->assertStringContainsString('<p>Beta</p>', $html);
        $this->assertStringContainsString('<p class="number">3</p>', $html);
        $this->assertStringContainsString('Featured', $html);
        $this->assertStringNotContainsString('Pinned', $html, 'A box that is not ticked is not shown.');
        $this->assertStringContainsString('<a href="mailto:hi@site.test">hi@site.test</a>', $html);
        $this->assertStringContainsString('<a href="https://x.test/?a=1" rel="noopener">', $html);
        $this->assertStringContainsString('<span class="swatch" style="background: #336699"></span>', $html);
        $this->assertStringContainsString('<time datetime="2026-10-22">22 October 2026</time>', $html);
        $this->assertStringContainsString('<pre><code>&lt;b&gt;x&lt;/b&gt;</code></pre>', $html);
        $this->assertStringContainsString('<p>Alpha, Beta</p>', $html);
        $this->assertStringNotContainsString('internal', $html);
    }

    public function test_a_stored_address_or_colour_cannot_run_script_or_style()
    {
        $html = $this->render('entry', ['entry' => $this->entry([
            'site' => $this->field('url', 'javascript:alert(1)', 'Website'),
            'hue' => $this->field('color', 'red; position: fixed; inset: 0', 'Colour'),
        ]), 'model' => ['slug' => 'posts', 'label' => 'Posts']]);

        $this->assertStringNotContainsString('href="javascript', $html);
        $this->assertStringContainsString('<p>javascript:alert(1)</p>', $html);
        $this->assertStringNotContainsString('style=', $html);
        $this->assertStringContainsString('red; position: fixed; inset: 0', $html);
    }

    public function test_files_show_as_images_or_links()
    {
        $html = $this->render('entry', ['entry' => $this->entry(
            [
                'cover' => $this->field('file', self::FILE, 'Cover'),
                'photo' => $this->field('file', '0b4a3d4e-7f1b-4c47-9f6e-1c2d3e4f5a03', 'Photo'),
                'docs' => $this->field('file', [self::FILE, '0b4a3d4e-7f1b-4c47-9f6e-1c2d3e4f5a02'], 'Documents'),
                'gone' => $this->field('file', '0b4a3d4e-7f1b-4c47-9f6e-ffffffffffff', 'Missing'),
            ],
            files: [
                self::FILE => new PresentedFile('https://site.test/files/a/cover.png', 'cover.png', 'image/png', 'A harbour at dusk'),
                '0b4a3d4e-7f1b-4c47-9f6e-1c2d3e4f5a02' => new PresentedFile('https://site.test/files/b/guide.pdf', 'guide.pdf', 'application/pdf'),
                '0b4a3d4e-7f1b-4c47-9f6e-1c2d3e4f5a03' => new PresentedFile('https://site.test/files/c/sea.jpg', 'sea.jpg', 'image/jpeg', '', 'https://site.test/files/c/sea.jpg?width=400 400w', 3000, 2000),
            ],
        ), 'model' => ['slug' => 'posts', 'label' => 'Posts']]);

        $this->assertMatchesRegularExpression('~<img src="https://site.test/files/a/cover.png"\s+alt="A harbour at dusk" loading="lazy">~', $html);
        $this->assertMatchesRegularExpression('~<img src="https://site.test/files/c/sea.jpg"\s+srcset="https://site.test/files/c/sea.jpg\?width=400 400w" sizes="[^"]+"\s+width="3000" height="2000"\s+alt="" loading="lazy">~', $html);
        $this->assertStringContainsString('<a href="https://site.test/files/b/guide.pdf">guide.pdf</a>', $html);
        $this->assertStringNotContainsString('Missing', $html, 'A field whose files are all gone shows nothing.');
    }

    public function test_links_to_other_entries_are_links_only_when_they_have_an_address()
    {
        $html = $this->render('entry', ['entry' => $this->entry(
            ['authors' => $this->field('relation', [1, 2], 'Authors'), 'editor' => $this->field('relation', [9], 'Editor')],
            links: ['authors' => [new PresentedLink(1, 'Ayu', 'https://site.test/team/ayu'), new PresentedLink(2, 'Budi <b>', null)]],
        ), 'model' => ['slug' => 'posts', 'label' => 'Posts']]);

        $this->assertStringContainsString('<a href="https://site.test/team/ayu">Ayu</a>', $html);
        $this->assertMatchesRegularExpression('~<li>\s*Budi &lt;b&gt;\s*</li>~', $html);
        $this->assertStringNotContainsString('Editor', $html);
    }

    public function test_a_list_links_each_entry_and_the_next_page()
    {
        $html = $this->render('list', [
            'entries' => [$this->entry(), $this->entry([], title: 'Second <post>', url: 'https://site.test/blog/second')],
            'route' => ['label' => 'Blog', 'path' => 'blog', 'newest_first' => true],
            'model' => ['slug' => 'posts', 'label' => 'Posts'],
            'next' => 'https://site.test/blog?after=abc',
        ]);

        $this->assertStringContainsString('<h1>Blog</h1>', $html);
        $this->assertStringContainsString('<a href="https://site.test/blog/hello">Hello world</a>', $html);
        $this->assertStringContainsString('<a href="https://site.test/blog/second">Second &lt;post&gt;</a>', $html);
        $this->assertStringContainsString('<time datetime="2026-10-22">22 October 2026</time>', $html);
        $this->assertStringContainsString('<a href="https://site.test/blog?after=abc" rel="next">Older</a>', $html);
    }

    public function test_the_last_page_of_a_list_has_no_older_link_and_an_empty_list_says_so()
    {
        $route = ['label' => 'Blog', 'path' => 'blog', 'newest_first' => true];
        $last = $this->render('list', ['entries' => [$this->entry()], 'route' => $route, 'model' => ['slug' => 'posts', 'label' => 'Posts'], 'next' => null]);
        $empty = $this->render('list', ['entries' => [], 'route' => $route, 'model' => ['slug' => 'posts', 'label' => 'Posts'], 'next' => null]);

        $this->assertStringNotContainsString('Older', $last);
        $this->assertStringContainsString('Nothing has been published here yet.', $empty);
        $this->assertStringNotContainsString('<ul class="entry-list">', $empty);
    }

    public function test_a_list_in_another_order_links_more_and_shows_no_date_it_has_none_of()
    {
        $html = $this->render('list', [
            'entries' => [new PresentedEntry(1, 'https://site.test/menu/rye', 'Rye', CarbonImmutable::parse('2026-10-22'), [
                'price' => $this->field('number', 6, 'Price'),
            ], new HtmlCleaner, orderedBy: 'price')],
            'route' => ['label' => 'Menu', 'path' => 'menu', 'newest_first' => false],
            'model' => ['slug' => 'breads', 'label' => 'Breads'],
            'next' => 'https://site.test/menu?after=abc',
        ]);

        $this->assertStringContainsString('<a href="https://site.test/menu?after=abc" rel="next">More</a>', $html);
        $this->assertStringNotContainsString('<time', $html);
    }

    public function test_the_not_found_page_leads_home()
    {
        $html = $this->render('404', []);

        $this->assertStringContainsString('<h1>Page not found</h1>', $html);
        $this->assertStringContainsString('<a href="https://site.test">Go to the home page</a>', $html);
    }

    public function test_a_hero_stands_beside_its_picture_or_on_the_sites_color()
    {
        $with = $this->blocks([$this->block('hero', ['title' => ['text', 'Open again'], 'picture' => ['file', self::FILE]], leads: true)]);

        $this->assertStringContainsString('<div class="hero hero--picture">', $with);
        $this->assertStringContainsString('<h1>Open again</h1>', $with);
        $this->assertStringContainsString('<div class="hero-picture">', $with);
        $this->assertStringContainsString('29rem', $with);
        $this->assertStringNotContainsString('loading="lazy"', $with, 'The picture at the top is not held back.');

        $without = $this->blocks([$this->block('hero', [
            'title' => ['text', 'Open again'],
            'text' => ['textarea', "From Monday.\n\nCome in."],
            'button_text' => ['text', 'Write to us'],
            'button_link' => ['url', 'https://site.test/contact'],
        ])]);

        $this->assertStringContainsString('<div class="hero hero--band">', $without);
        $this->assertStringContainsString('<h2>Open again</h2>', $without);
        $this->assertStringContainsString('<p class="multiline">Come in.</p>', $without);
        $this->assertStringContainsString('<a class="block-button" href="https://site.test/contact">Write to us</a>', $without);
        $this->assertStringNotContainsString('<img', $without);

        // With nothing to say there is no empty band.
        $this->assertSame('', $this->blocks([$this->block('hero', [])]));
    }

    public function test_a_list_row_shows_the_entrys_picture_only_where_there_is_one()
    {
        $pictured = $this->entry(['photo' => $this->field('file', self::FILE, 'Photo')], files: $this->photos(), title: 'Rye', url: 'https://site.test/blog/rye');
        $list = fn (array $entries) => $this->render('list', [
            'entries' => $entries,
            'route' => ['label' => 'Blog', 'path' => 'blog', 'newest_first' => true],
            'model' => ['slug' => 'posts', 'label' => 'Posts'],
            'next' => null,
        ]);

        $html = $list([$pictured, $this->entry()]);

        $this->assertSame(1, substr_count($html, '<li class="has-picture">'));
        $this->assertSame(1, substr_count($html, '<img'));
        $this->assertStringContainsString('sizes="(min-width: 40rem) 14rem, 7rem"', $html);
        $this->assertStringContainsString('<a href="https://site.test/blog/rye">Rye</a>', $html);

        $plain = $list([$this->entry()]);

        $this->assertStringNotContainsString('<img', $plain);
        $this->assertStringNotContainsString('has-picture', $plain);
    }

    public function test_every_block_type_is_drawn_once_by_the_theme()
    {
        $picture = ['file', self::FILE];
        $blocks = [
            $this->block('hero', ['title' => ['text', 'Welcome'], 'picture' => $picture]),
            $this->block('text', ['body' => ['rich_text', '<p>Bread since 1998.</p>']]),
            $this->block('picture', ['picture' => $picture, 'caption' => ['text', 'The oven']]),
            $this->block('picture_text', ['picture' => $picture, 'title' => ['text', 'Our oven'], 'text' => ['rich_text', '<p>Brick.</p>'], 'side' => ['select', 'right']]),
            $this->block('gallery', ['pictures' => ['file', [self::FILE]]]),
            $this->block('quote', ['text' => ['textarea', 'Best bread.'], 'name' => ['text', 'Sari']]),
            $this->block('question', ['question' => ['text', 'Do you deliver?'], 'answer' => ['rich_text', '<p>On Saturday.</p>']]),
            $this->block('frontend.newest', ['title' => ['text', 'News']]),
            $this->block('frontend.contact', ['title' => ['text', 'Write to us']]),
        ];

        $html = $this->blocks($blocks, shared: [
            'entries' => [$this->entry(['photo' => $this->field('file', self::FILE, 'Photo')], files: $this->photos())],
            'business' => ['phone' => '0274 1234', 'phone_url' => 'tel:02741234', 'email' => '', 'email_url' => '', 'address' => '', 'hours' => '', 'links' => []],
        ], form: new HtmlString('<section id="contact-form">Form</section>'));

        foreach ($blocks as $block) {
            $this->assertSame(1, substr_count($html, 'class="block block--'.str_replace('.', '-', $block->type).'"'), $block->type);
        }

        foreach ([
            'class="hero hero--picture"',
            '<p>Bread since 1998.</p>',
            'sizes="(min-width: 54rem) 52rem, calc(100vw - 2rem)"',
            'class="picture-text picture-text--right"',
            // A gallery of one picture.
            'sizes="(min-width: 62rem) 60rem, calc(100vw - 2rem)"',
            '<figcaption>Sari</figcaption>',
            '<summary>Do you deliver?</summary>',
            '<li class="has-picture">',
            '<div class="contact-beside">',
        ] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }

        $this->assertStringNotContainsString('style=', $html);
    }

    public function test_the_business_details_stand_beside_the_contact_form_and_never_beside_its_place_holder()
    {
        $business = ['phone' => '0274 1234', 'phone_url' => 'tel:02741234', 'email' => '', 'email_url' => '', 'address' => '', 'hours' => '', 'links' => []];
        $page = fn (string $contact, array $details) => $this->render('home', ['entry' => null, 'contact' => new HtmlString($contact), 'business' => $details]);

        $this->assertStringContainsString('<div class="contact-beside">', $page('<section id="contact-form">Form</section>', $business));
        $this->assertStringNotContainsString('contact-beside', $page('<section id="contact-form">Form</section>', []));

        // A block holds the form, and the marker is taken out of the page later.
        $held = $page('<!--contact-form-place-->', $business);

        $this->assertStringContainsString('<!--contact-form-place-->', $held);
        $this->assertStringNotContainsString('contact-beside', $held);
    }

    public function test_the_stylesheet_follows_the_visitors_colour_setting_and_loads_nothing_from_elsewhere()
    {
        $css = (string) file_get_contents(base_path('themes/default/assets/theme.css'));

        $this->assertStringContainsString('prefers-color-scheme: dark', $css);
        $this->assertStringContainsString('color-scheme: light dark', $css);
        $this->assertDoesNotMatchRegularExpression('/@import|url\(|gradient/i', $css);
    }

    public function test_a_long_word_in_the_menu_or_on_a_button_breaks_instead_of_widening_the_page()
    {
        $css = (string) file_get_contents(base_path('themes/default/assets/theme.css'));

        // Unlike the body's break-word, this counts when the narrowest width of
        // a flex item or an inline block is worked out.
        $this->assertMatchesRegularExpression('~^\.site-header ul \{[^}]*overflow-wrap: anywhere;~m', $css);
        $this->assertMatchesRegularExpression('~^\.block-button \{[^}]*overflow-wrap: anywhere;~m', $css);
        $this->assertMatchesRegularExpression('~^\.site-header nav \{[^}]*min-width: 0;~m', $css);
    }

    public function test_a_gallery_of_one_or_two_pictures_asks_for_them_at_the_size_they_are_shown()
    {
        foreach ([
            1 => '(min-width: 62rem) 60rem, calc(100vw - 2rem)',
            2 => '(min-width: 62rem) 30rem, (min-width: 40rem) 50vw, calc(100vw - 2rem)',
            3 => '(min-width: 70rem) 17rem, (min-width: 40rem) 33vw, 50vw',
        ] as $count => $sizes) {
            $html = $this->blocks([$this->block('gallery', ['pictures' => ['file', array_fill(0, $count, self::FILE)]])]);

            $this->assertSame($count, substr_count($html, 'sizes="'.$sizes.'"'), "{$count} pictures");
        }

        // The stylesheet shows one or two larger, as those sizes say.
        $this->assertStringContainsString('.gallery:not(:has(> :nth-child(3))) {', (string) file_get_contents(base_path('themes/default/assets/theme.css')));
    }

    /**
     * @param  list<PresentedBlock>  $blocks
     * @param  array<string, mixed>  $shared  What every block's template gets besides the block.
     */
    private function blocks(array $blocks, array $shared = [], ?HtmlString $form = null): string
    {
        $renderer = app(BlockRenderer::class);
        $renderer->with($this->theme(), [
            'site' => ['name' => 'My site', 'locale' => 'en', 'url' => 'https://site.test'],
            'theme' => $this->theme(),
            'business' => [],
            ...$shared,
        ], $form ?? new HtmlString(''));

        return (string) $renderer->html($blocks);
    }

    /**
     * @param  array<string, array{string, mixed}>  $values  The type and value of each, by key.
     */
    private function block(string $type, array $values, bool $leads = false): PresentedBlock
    {
        $fields = array_map(fn (array $value) => $this->field($value[0], $value[1], 'Label'), $values);
        $entry = new PresentedEntry(0, '', '', CarbonImmutable::parse('2026-10-22'), $fields, new HtmlCleaner, files: $this->photos());

        return new PresentedBlock(substr(md5($type), 0, 8), $type, 'Label', $entry, ['button_link' => 'button_text'], $leads);
    }

    /**
     * @return array<string, PresentedFile>
     */
    private function photos(): array
    {
        return [self::FILE => new PresentedFile('https://site.test/files/c/sea.jpg', 'sea.jpg', 'image/jpeg', 'The sea', 'https://site.test/files/c/sea.jpg?width=400 400w', 3000, 2000)];
    }

    private function theme(): Theme
    {
        return new Theme('default', base_path('themes/default'), ThemeManifest::load(base_path('themes/default')));
    }

    /**
     * Renders a template with the variables the contract gives every
     * template, and $data on top.
     *
     * @param  array<string, mixed>  $data
     */
    private function render(string $template, array $data): string
    {
        return view('theme::'.$template, [
            'site' => ['name' => 'My site', 'locale' => 'en_GB', 'url' => 'https://site.test'],
            'theme' => $this->theme(),
            'menu' => [
                ['label' => 'About', 'url' => 'https://site.test/about', 'current' => false],
                ['label' => 'Blog', 'url' => 'https://site.test/blog', 'current' => true],
            ],
            'page' => ['title' => 'My site', 'description' => 'A site about things', 'url' => 'https://site.test', 'head' => new HtmlString('<title>My site</title>')],
            'contact' => new HtmlString(''),
            ...$data,
        ])->render();
    }

    /**
     * @param  array<string, array{label: string, type: string, value: mixed, labels: array<string, string>}>  $fields  Replaces the default fields when given.
     * @param  array<string, PresentedFile>  $files
     * @param  array<string, list<PresentedLink>>  $links
     */
    private function entry(array $fields = [], array $files = [], array $links = [], string $title = 'Hello world', string $url = 'https://site.test/blog/hello'): PresentedEntry
    {
        return new PresentedEntry(
            id: 1,
            url: $url,
            title: $title,
            createdAt: CarbonImmutable::parse('2026-10-22 10:00:00'),
            fields: [
                'title' => $this->field('text', $title, 'Title'),
                'slug' => $this->field('text', 'hello', 'Slug'),
                ...($fields === [] ? [
                    'summary' => $this->field('textarea', 'A short summary.', 'Summary'),
                    'body' => $this->field('rich_text', '<p>First paragraph</p>', 'Body'),
                    'posted' => $this->field('datetime', '2026-10-22 00:00:00', 'Posted on'),
                    'day' => $this->field('select', 'sun', 'Day', ['sun' => 'Sunday']),
                ] : $fields),
            ],
            cleaner: new HtmlCleaner,
            leave: ['title', 'slug'],
            files: $files,
            links: $links,
        );
    }

    /**
     * @param  array<string, string>  $labels
     * @return array{label: string, type: string, value: mixed, labels: array<string, string>}
     */
    private function field(string $type, mixed $value, string $label, array $labels = []): array
    {
        return ['label' => $label, 'type' => $type, 'value' => $value, 'labels' => $labels];
    }
}
