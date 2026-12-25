<?php

namespace Tests\Feature\Website;

use App\Blocks\BlocksRule;
use App\Blocks\BlockTypeRegistry;
use App\Models\Module;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\Site;
use App\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\View\ViewException;
use Modules\Frontend\FrontendMatch;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\PageRenderer;
use Modules\Frontend\SitePageProps;
use Modules\Frontend\ThemeManager;
use StarDust\Read\Entry;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

class ThemeBlocksTest extends TestCase
{
    use RefreshDatabase;
    use WithWebsiteModule;

    private string $root;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();
        $this->site = Site::findOrFail(config('starsystem.default_site'));
        app(CurrentSite::class)->set($this->site);

        $files = new Filesystem;
        $this->root = sys_get_temp_dir().'/theme-blocks-'.uniqid();

        foreach (['default', 'market'] as $theme) {
            $files->copyDirectory(base_path('themes/default'), "{$this->root}/{$theme}");
        }

        $value = ['title' => ['label' => 'Title', 'type' => 'text', 'required' => true]];
        $files->put("{$this->root}/market/theme.json", json_encode(['name' => 'Market', 'version' => '1.0.0', 'requires' => ['starsystem' => '^0.1'], 'blocks' => [
            'price_table' => ['label' => 'Price table', 'description' => 'Two prices.', 'values' => $value],
            'unwritten' => ['label' => 'Unwritten', 'values' => $value],
            'money' => ['label' => 'Money', 'values' => ['price' => ['label' => 'Price', 'type' => 'money']]],
            'odd' => ['label' => 'Odd', 'values' => ['count' => ['label' => 'Count', 'type' => 'number', 'settings' => ['whole' => 'many']]]],
            'hero' => ['label' => 'Another hero', 'values' => $value],
        ]]));
        $files->ensureDirectoryExists("{$this->root}/market/views/blocks");

        foreach (['price_table', 'money', 'odd', 'hero'] as $name) {
            $files->put("{$this->root}/market/views/blocks/{$name}.blade.php", '<p class="price">{{ $block->text(\'title\') }} at {{ $site[\'name\'] }}</p>');
        }

        $this->app->instance(ThemeManager::class, new ThemeManager($this->root, 'default'));
    }

    protected function tearDown(): void
    {
        View::replaceNamespace('theme', [base_path('themes/default/views')]);
        (new Filesystem)->deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_a_theme_block_is_offered_where_its_theme_is_used_and_drawn_after_a_change_of_theme()
    {
        $key = 'frontend.market.price_table';
        $block = ['id' => 'aaaaaaaa', 'type' => $key, 'data' => ['title' => 'Bread']];
        $types = app(BlockTypeRegistry::class);

        $this->assertNotNull($types->find($key));
        $this->assertSame('frontend', $types->module($key));
        $this->assertFalse($types->isOffered($key, $this->site));
        $this->assertSame(["Block 1 (Price table) can't be used on this site."], $this->problems([$block]));

        $this->site->theme = 'market';
        $this->assertTrue($types->isOffered($key, $this->site));
        $this->assertSame([], $this->problems([$block]));
        $this->assertStringContainsString('<p class="price">Bread at ', $this->page([$block]));

        $this->site->theme = 'default';
        $html = $this->page([$block]);
        $this->assertStringContainsString('class="block block--frontend-market-price_table"', $html);
        $this->assertStringContainsString('<p class="price">Bread at ', $html);
    }

    public function test_a_block_that_cannot_work_is_left_out_and_the_website_page_says_why()
    {
        $this->site->theme = 'market';
        $props = app(SitePageProps::class)->props(request());
        $themes = array_column($props['themes'], null, 'name');

        $this->assertSame([
            'The block unwritten of this theme is left out. The theme has no views/blocks/unwritten.blade.php.',
            'The block money of this theme is left out. The value "price" has the type "money", which a block can\'t use.',
            'The block odd of this theme is left out. The value "count" has a wrong setting. The whole numbers only field must be true or false.',
            'The block hero of this theme is left out. The name "hero" is taken by a block of StarSystem, which views/blocks/hero.blade.php draws.',
        ], $themes['market']['block_problems']);
        $this->assertSame([], $themes['default']['block_problems']);
        $this->assertSame(['frontend.market.price_table'], array_values(preg_grep('/^frontend\.market\./', array_keys(app(BlockTypeRegistry::class)->all()))));
        $this->assertNull(Module::where('slug', 'frontend')->sole()->last_error);
    }

    public function test_a_theme_template_that_fails_costs_the_page_that_block_only()
    {
        $files = new Filesystem;
        $files->ensureDirectoryExists("{$this->root}/market/views/partials");
        $files->put("{$this->root}/market/views/partials/price.blade.php", '<p>Per loaf</p>');
        $files->put("{$this->root}/market/views/blocks/price_table.blade.php", "@include('theme::partials.price')");
        $files->put("{$this->root}/market/views/blocks/text.blade.php", '{{ $missing }}');
        $price = ['id' => 'aaaaaaaa', 'type' => 'frontend.market.price_table', 'data' => ['title' => 'Bread']];
        $text = ['id' => 'bbbbbbbb', 'type' => 'text', 'data' => ['body' => '<p>Come in.</p>']];
        $note = fn () => (string) Module::where('slug', 'frontend')->sole()->last_error;

        // The theme in use is at fault for its own template, and no module is.
        $this->site->theme = 'market';
        $html = $this->page([$price, $text], preview: true);
        $this->assertStringContainsString('Per loaf', $html);
        $this->assertStringContainsString('This block (Text) could not be shown. The reason is in the log.', $html);
        $this->assertSame('', $note());

        // The block of the former theme looks for a part the new one lacks.
        $this->site->theme = 'default';
        $html = $this->page([$price, $text]);
        $this->assertStringContainsString('Come in.', $html);
        $this->assertStringNotContainsString('price_table', $html);
        $this->assertStringContainsString('</html>', $html);
        $this->assertStringStartsWith('Its block type frontend.market.price_table could not be drawn: ', $note());

        // Outside a block, a mistake in the theme fails the page.
        $files->put("{$this->root}/market/views/entry-pages.blade.php", '{{ $missing }}');
        $this->site->theme = 'market';
        $this->expectException(ViewException::class);
        $this->page([$text]);
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<string>
     */
    private function problems(array $blocks): array
    {
        return Validator::make(['body' => $blocks], ['body' => [new BlocksRule([])]])->errors()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     */
    private function page(array $blocks, bool $preview = false): string
    {
        $fields = collect([['slug', 'text'], ['title', 'text'], ['content', 'blocks']])->map(fn (array $field) => (new SchemaField)->forceFill([
            'id' => (string) Str::uuid(), 'key' => $field[0], 'label' => ucfirst($field[0]), 'type' => $field[1], 'settings' => [],
        ]));
        $model = (new SchemaModel)->forceFill(['id' => 7, 'slug' => 'pages', 'label' => 'Pages'])->setRelation('fields', $fields->values());
        $route = new FrontendRoute(7, '', $fields[0]->id, $fields[1]->id, false, null, 'Pages');
        $entry = new Entry(1, 1, 1, ['slug' => 'about', 'title' => 'Welcome', 'content' => $blocks], CarbonImmutable::parse('2026-10-22'), null);

        return app(PageRenderer::class)->html(new FrontendMatch(FrontendMatch::ENTRY, $route, $model, $entry, routes: [$route]), preview: $preview);
    }
}
