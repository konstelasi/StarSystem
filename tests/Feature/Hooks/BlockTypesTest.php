<?php

namespace Tests\Feature\Hooks;

use App\Blocks\BlockField;
use App\Blocks\BlockList;
use App\Blocks\BlocksRule;
use App\Blocks\BlockType;
use App\Blocks\BlockTypeRegistry;
use App\Blocks\BlockTypes;
use App\Hooks\HookRegistry;
use App\Hooks\Owner;
use App\Models\Module;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\Site;
use App\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Frontend\Blocks\ContactBlock;
use Modules\Frontend\Blocks\NewestBlock;
use Modules\Frontend\FrontendMatch;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\PageRenderer;
use RuntimeException;
use StarDust\Read\Entry;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

class BlockTypesTest extends TestCase
{
    use RefreshDatabase;
    use WithWebsiteModule;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();
        $this->site = Site::findOrFail(config('starsystem.default_site'));
        app(CurrentSite::class)->set($this->site);
        Module::create(['slug' => 'shop', 'name' => 'Shop', 'version' => '1.0.0', 'enabled' => true, 'installed_at' => now()]);
    }

    public function test_a_modules_type_is_offered_saved_and_shown()
    {
        $this->add('shop.product', new ProductBlock);
        $types = app(BlockTypeRegistry::class);

        $this->assertSame('shop', $types->module('shop.product'));
        $this->assertNull($types->module('hero'));
        // What the website module's own blocks hold isn't for AI help to write.
        $this->assertFalse($types->find(NewestBlock::KEY)?->suggested());
        $this->assertFalse($types->find(ContactBlock::KEY)?->suggested());
        $this->assertContains('shop.product', array_keys($types->offered($this->site)));
        $form = array_column($types->forForm($this->site), null, 'key');
        $this->assertTrue($form['shop.product']['offered']);
        $this->assertSame('Product', $form['shop.product']['label']);

        $blocks = app(BlockList::class)->normalize([['id' => 'aaaaaaaa', 'type' => 'shop.product', 'data' => ['name' => 'Sourdough', 'price' => '45000']]]);
        $this->assertEquals(['name' => 'Sourdough', 'price' => 45000], $blocks[0]['data']);
        $this->assertSame([], $this->problems($blocks));
        $this->assertSame(['body.0.data.name' => 'The Name in block 1 (Product) field is required.'], $this->problems([['id' => 'bbbbbbbb', 'type' => 'shop.product', 'data' => ['name' => '']]]));

        $html = $this->page($blocks);
        $this->assertStringContainsString('<div id="block-aaaaaaaa" class="block block--shop-product">', $html);
        $this->assertStringContainsString('<p class="product">Sourdough costs 45000</p>', $html);
    }

    public function test_a_type_not_offered_on_the_site_can_be_kept_but_not_added()
    {
        $this->add('shop.product', new ProductBlock(offeredHere: false));
        $block = ['id' => 'aaaaaaaa', 'type' => 'shop.product', 'data' => ['name' => 'Rye']];

        $this->assertNotContains('shop.product', array_keys(app(BlockTypeRegistry::class)->offered($this->site)));
        $this->assertFalse(array_column(app(BlockTypeRegistry::class)->forForm($this->site), 'offered', 'key')['shop.product']);
        $this->assertSame(['body.0' => "Block 1 (Product) can't be used on this site."], $this->problems([$block]));
        // One the entry holds is edited as any other.
        $this->assertSame([], $this->problems([[...$block, 'data' => ['name' => 'Rye bread']]], [$block]));
    }

    public function test_a_broken_type_is_left_out_and_noted_and_the_others_stay()
    {
        $this->add('shop.broken', new ProductBlock(key: 'shop.broken', breaks: true));
        $this->add('shop.elsewhere', new ProductBlock(key: 'blog.post'));
        $this->add('shop.product', new ProductBlock);

        $types = app(BlockTypeRegistry::class)->all();

        $this->assertArrayHasKey('shop.product', $types);
        $this->assertArrayNotHasKey('shop.broken', $types);
        $this->assertArrayNotHasKey('blog.post', $types);
        $this->assertStringStartsWith('Its block type blog.post failed: UnexpectedValueException: Its key() answers "blog.post"', (string) Module::where('slug', 'shop')->sole()->last_error);
    }

    public function test_a_type_that_throws_is_noted_by_its_key()
    {
        $this->add('shop.broken', new ProductBlock(key: 'shop.broken', breaks: true));

        $this->assertArrayNotHasKey('shop.broken', app(BlockTypeRegistry::class)->all());
        $this->assertStringStartsWith('Its block type shop.broken failed: RuntimeException: No values today.', (string) Module::where('slug', 'shop')->sole()->last_error);
    }

    public function test_a_block_that_fails_is_left_out_and_the_rest_of_the_page_stays()
    {
        Exceptions::fake();
        $this->add('shop.product', new ProductBlock(template: 'broken'));
        $text = fn (string $id, string $words) => ['id' => $id, 'type' => 'text', 'data' => ['body' => "<p>{$words}</p>"]];
        $product = fn (string $id) => ['id' => $id, 'type' => 'shop.product', 'data' => ['name' => 'Rye']];
        $blocks = [$text('aaaaaaaa', 'Before it.'), $product('bbbbbbbb'), $product('cccccccc'), $text('dddddddd', 'After it.')];

        $html = $this->page($blocks);

        $this->assertStringContainsString('Before it.', $html);
        $this->assertStringContainsString('After it.', $html);
        $this->assertStringContainsString('</html>', $html);
        $this->assertStringNotContainsString('block--shop-product', $html);
        $this->assertStringNotContainsString('could not be shown', $html);
        $this->assertStringStartsWith('Its block type shop.product could not be drawn: ', (string) Module::where('slug', 'shop')->sole()->last_error);
        Exceptions::assertReportedCount(1);

        $preview = $this->page($blocks, preview: true);

        $this->assertSame(2, substr_count($preview, 'This block (Product) could not be shown. The reason is in the log.'));
        $this->assertStringContainsString('After it.', $preview);
    }

    public function test_a_module_that_does_not_list_the_point_is_refused()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Shop attaches to block_type, which its module.json doesn\'t list under "points".');

        $this->add('shop.product', new ProductBlock, points: []);
    }

    /**
     * @param  list<string>  $points
     */
    private function add(string $key, BlockType $type, array $points = ['block_type']): void
    {
        app(HookRegistry::class)->asOwner(new Owner('shop', 'Shop', $points), fn () => app(BlockTypes::class)->add($key, $type));
        $this->app->forgetInstance(BlockTypeRegistry::class);
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  list<array<string, mixed>>|null  $held
     * @return array<string, string>
     */
    private function problems(array $blocks, ?array $held = null): array
    {
        $validator = Validator::make(['body' => $blocks], ['body' => [new BlocksRule(['held' => $held])]]);

        return array_map(fn (array $messages) => $messages[0], $validator->errors()->messages());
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

/**
 * A module's block type, as broken or as shy as a test needs it.
 */
class ProductBlock extends BlockType
{
    public function __construct(private readonly string $key = 'shop.product', private readonly bool $offeredHere = true, private readonly bool $breaks = false, private readonly string $template = 'product') {}

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return 'Product';
    }

    public function description(): string
    {
        return 'One thing that is for sale.';
    }

    public function icon(): string
    {
        return 'calendar';
    }

    public function fields(): array
    {
        if ($this->breaks) {
            throw new RuntimeException('No values today.');
        }

        return [new BlockField('name', 'Name', 'text', required: true), new BlockField('price', 'Price', 'number')];
    }

    public function offered(Site $site): bool
    {
        return $this->offeredHere;
    }

    public function template(): ?string
    {
        return __DIR__."/../../Fixtures/blocks/{$this->template}.blade.php";
    }
}
