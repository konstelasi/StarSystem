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
use Illuminate\Support\Str;
use Modules\Frontend\FrontendMatch;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\Menu;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The order of the menu, on the public site and on the Website page. One
 * scenario, because a StarDust test costs set-up and a drain however small.
 */
class MenuOrderTest extends TestCase
{
    use RefreshDatabase, UsesStarDust, WithWebsiteModule;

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

    public function test_the_menu_follows_the_chosen_order()
    {
        config(['starsystem.multisite' => true]);

        $pages = $this->model('pages');
        $posts = $this->model('posts');
        $entries = app(EntryManager::class);
        $page = fn (string $slug) => $entries->create($pages, ['slug' => $slug, 'title' => Str::headline($slug), 'published' => 1, 'in_menu' => 1]);

        $page('home');
        $contact = $page('contact');
        $services = $page('services');
        $this->drain();

        $rows = [
            (new FrontendRoute($pages->id, '', $this->field($pages, 'slug'), $this->field($pages, 'title'), false, 'home', 'Pages', menuField: $this->field($pages, 'in_menu')))->toArray()
                + ['published_field' => $this->field($pages, 'published')],
            (new FrontendRoute($posts->id, 'blog', $this->field($posts, 'slug'), $this->field($posts, 'title'), true, null, 'Journal'))->toArray()
                + ['published_field' => $this->field($posts, 'published')],
        ];
        $this->store($rows);

        // With nothing chosen, the pages oldest first and then the lists.
        $this->assertMenu(['Home', 'Contact', 'Services', 'Journal']);

        // Pages and lists mix. A key of nothing and a value that is no key change nothing.
        $this->store($rows, ["list:{$posts->id}", "page:{$services}", 'page:999999999', 'nonsense', 7]);
        $this->assertMenu(['Home', 'Journal', 'Services', 'Contact']);

        // A new page goes to the end.
        $news = $page('news');
        $this->drain();
        $this->assertMenu(['Home', 'Journal', 'Services', 'Contact', 'News']);

        // A deleted page leaves the rest in order.
        $entries->trash($pages, $entries->get($pages, $services));
        $this->assertMenu(['Home', 'Journal', 'Contact', 'News']);

        // A theme gets no key with a line.
        $items = app(Menu::class)->items(FrontendMatch::none()->withRoutes(app(FrontendSettings::class)->routes()), 'en');
        $this->assertSame(['label', 'url', 'current'], array_keys($items[1]));

        // The Website page lists the same lines after Home, each with its key.
        $lines = $this->actingAs(User::factory()->installOwner()->create())
            ->get('http://'.$this->site->domains[0].'/admin/pages/frontend/site')
            ->assertOk()
            ->inertiaProps('props.menu');

        $this->assertSame([
            ['key' => "list:{$posts->id}", 'label' => 'Journal'],
            ['key' => "page:{$contact}", 'label' => 'Contact'],
            ['key' => "page:{$news}", 'label' => 'News'],
        ], $lines);
    }

    /**
     * @param  list<string>  $labels
     */
    private function assertMenu(array $labels): void
    {
        $response = $this->get('http://'.$this->site->domains[0].'/blog')->assertOk();
        preg_match('~<nav\b.*?</nav>~s', $response->getContent(), $nav);
        preg_match_all('~<a href="[^"]*"[^>]*>([^<]*)</a>~', $nav[0] ?? '', $links);

        $this->assertSame($labels, $links[1]);
    }

    /**
     * Writes the address table and the order of the menu into the current
     * site's settings as they are.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<mixed>  $menu
     */
    private function store(array $rows, array $menu = []): void
    {
        $this->site->update(['settings' => [...($this->site->settings ?? []), 'frontend' => ['routes' => $rows, 'menu' => $menu], 'public_access' => ['models' => $rows]]]);
    }

    private function field(SchemaModel $model, string $key): string
    {
        return SchemaField::query()->where('model_id', $model->id)->where('key', $key)->sole()->id;
    }

    private function model(string $slug): SchemaModel
    {
        $result = app(SchemaManager::class)->createModel(new ModelSchema($slug, Str::headline($slug), fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'in_menu', 'In the menu', 'checkbox', filterable: true),
        ]));

        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());

        return $result->model;
    }
}
