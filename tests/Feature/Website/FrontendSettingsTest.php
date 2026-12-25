<?php

namespace Tests\Feature\Website;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use App\Sites\CurrentSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\InvalidFrontendSettings;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * Each test costs StarDust's set-up and drain, so a test checks several
 * things on one model. Only a valid table needs fields that are indexed,
 * and only the first test drains. The rest run on a model whose filterable
 * fields are still being indexed, which is also how that problem is shown.
 */
class FrontendSettingsTest extends TestCase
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

    public function test_a_valid_table_saves_reads_back_and_leaves_other_settings_alone()
    {
        $pages = $this->pages(drain: true);
        $this->site->update(['settings' => ['two_factor_roles' => [3, 4], 'frontend' => ['other' => true]]]);

        app(PublicAccess::class)->put(new PublicModel($pages->id, $this->field($pages, 'published')));
        $this->assertSame([], $this->settings()->problems([$this->row($pages, ['path' => 'blog'])]));

        $this->settings()->save([$this->row($pages, ['path' => '/blog/', 'list' => true, 'label' => 'Journal'])]);

        // Made private, the row is kept for the admin and shows nothing.
        app(PublicAccess::class)->forget($pages->id);
        $this->assertSame([], $this->settings()->routes());
        $this->assertCount(1, $this->settings()->rows());

        app(PublicAccess::class)->put(new PublicModel($pages->id, $this->field($pages, 'published')));
        $routes = $this->settings()->routes();

        $this->assertCount(1, $routes);
        $this->assertSame($pages->id, $routes[0]->modelId);
        $this->assertSame('blog', $routes[0]->path);
        $this->assertSame($this->field($pages, 'slug'), $routes[0]->slugField);
        $this->assertSame($this->field($pages, 'title'), $routes[0]->titleField);
        $this->assertTrue($routes[0]->list);
        $this->assertNull($routes[0]->homeSlug);
        $this->assertSame('Journal', $routes[0]->label);

        $settings = $this->site->refresh()->settings;
        $this->assertSame([3, 4], $settings['two_factor_roles']);
        $this->assertTrue($settings['frontend']['other']);

        // A blank label becomes the model's own, and the root model names its home page.
        $this->settings()->save([$this->row($pages, ['path' => '', 'home_slug' => 'home', 'label' => ''])]);

        $route = $this->settings()->routes()[0];
        $this->assertTrue($route->isRoot());
        $this->assertSame('home', $route->homeSlug);
        $this->assertSame('Pages', $route->label);
        // A row from before there was a menu box reads as having none.
        $this->assertNull($route->menuField);

        $this->settings()->save([$this->row($pages, ['path' => '', 'menu_field' => $this->field($pages, 'in_menu')])]);
        $this->assertSame($this->field($pages, 'in_menu'), $this->settings()->routes()[0]->menuField);

        // A box that has gone leaves the page where it was.
        $this->store([$this->row($pages, ['path' => '', 'published_field' => null, 'menu_field' => (string) Str::uuid()])]);
        $this->assertNull($this->settings()->routes()[0]->menuField);
        $this->assertNull($this->settings()->rows()[0]->menuField);

        $this->settings()->save([]);
        $this->assertSame([], $this->settings()->routes());
    }

    public function test_a_table_with_problems_is_not_saved_and_names_the_row()
    {
        $pages = $this->pages();

        try {
            $this->settings()->save([$this->row($pages, ['path' => 'blog']), $this->row($pages, ['path' => 'login'])]);
            $this->fail('The table should not have saved.');
        } catch (InvalidFrontendSettings $e) {
            $this->assertSame([0, 1], array_keys($e->problems));
            $this->assertContains('This address is used by StarSystem. Pick another.', $e->problems[1]);
            $this->assertStringContainsString('used by StarSystem', $e->getMessage());
        }

        $this->assertSame([], $this->settings()->routes());
    }

    public function test_every_row_needs_a_model_that_exists_on_this_site()
    {
        $pages = $this->pages();
        $missing = "This model doesn't exist or is being deleted.";

        $this->assertProblem($this->row(null), 'Pick a model for each address.');
        $this->assertProblem(['path' => 'blog'], 'Pick a model for each address.');
        $this->assertProblem($this->row(null, ['model_id' => 999999]), $missing);

        $row = $this->row($pages);
        $pages->update(['status' => SchemaModel::DELETING]);
        $this->assertProblem($row, $missing);
        $pages->update(['status' => SchemaModel::ACTIVE]);

        $this->asSite($this->makeSite(Str::lower(Str::random(12)).'.test'));
        $this->assertProblem($row, $missing);
    }

    public function test_an_address_is_lowercase_words_that_starsystem_and_no_other_row_uses()
    {
        $pages = $this->pages();
        $posts = $this->pages('posts', 'Posts');
        $shape = 'An address is made of lowercase letters, digits and single hyphens, up to 64 characters.';

        foreach (['Blog', 'my blog', 'a--b', '-blog', 'blog-', 'a/b', "caf\u{e9}", str_repeat('a', 65)] as $path) {
            $this->assertProblem($this->row($pages, ['path' => $path]), $shape);
        }

        foreach (['blog', 'a', 'my-blog-2', str_repeat('a', 64), '/blog/'] as $path) {
            $this->assertNotContains($shape, $this->settings()->problems([$this->row($pages, ['path' => $path])])[0] ?? [], "{$path} should be fine");
        }

        foreach (['admin', 'login', 'invitations', 'files'] as $path) {
            $this->assertProblem($this->row($pages, ['path' => $path]), 'This address is used by StarSystem. Pick another.');
        }

        $this->assertContains(
            'Another row already uses this address.',
            $this->settings()->problems([$this->row($pages, ['path' => 'blog']), $this->row($posts, ['path' => 'blog'])])[1],
        );

        $this->assertContains(
            'This model is already published at another address.',
            $this->settings()->problems([$this->row($pages, ['path' => 'blog']), $this->row($pages, ['path' => 'news'])])[1],
        );

        $this->assertContains(
            'Only one model can have no address.',
            $this->settings()->problems([$this->row($pages, ['path' => '']), $this->row($posts, ['path' => ''])])[1],
        );
    }

    public function test_the_address_field_must_be_a_required_filterable_text_field_that_is_indexed()
    {
        $pages = $this->pages();

        $this->assertProblem($this->row($pages, ['slug_field' => '']), "Pick the field that holds each entry's address.");
        $this->assertProblem($this->row($pages, ['slug_field' => (string) Str::uuid()]), "Pick the field that holds each entry's address.");
        $this->assertProblem($this->row($pages, ['slug_field' => $this->field($pages, 'summary')]), "\"Summary\" can't hold an address. Pick a text field.");
        $this->assertProblem($this->row($pages, ['slug_field' => $this->field($pages, 'plain')]), 'Make "Plain" filterable in the builder so entries can be found by it.');
        $this->assertProblem($this->row($pages, ['slug_field' => $this->field($pages, 'loose')]), 'Make "Loose" required so every entry has an address.');
        $this->assertProblem($this->row($pages), '"Slug" is still being indexed. Try again in a minute, once the background work has run.');
    }

    public function test_the_title_field_must_name_an_entry()
    {
        $pages = $this->pages();

        $this->assertProblem($this->row($pages, ['title_field' => '']), 'Pick the field that names each entry.');
        $this->assertProblem($this->row($pages, ['title_field' => $this->field($pages, 'body')]), "\"Body\" can't name entries. Pick a text, text area, email or URL field.");
        $this->assertNotContains('Pick the field that names each entry.', $this->settings()->problems([$this->row($pages, ['title_field' => $this->field($pages, 'summary')])])[0]);
    }

    public function test_a_list_and_a_home_page_need_the_right_address()
    {
        $pages = $this->pages();

        $this->assertProblem($this->row($pages, ['path' => '', 'list' => true]), 'A list needs an address.');
        $this->assertProblem($this->row($pages, ['path' => 'blog', 'home_slug' => 'home']), 'Only the model with no address has a home page.');
        $this->assertProblem($this->row($pages, ['path' => '', 'home_slug' => 'Home Page']), 'The home page address is made of lowercase letters, digits and single hyphens.');
        $this->assertProblem($this->row($pages, ['label' => str_repeat('a', 101)]), 'The menu label can be up to 100 characters.');
    }

    public function test_the_menu_box_must_be_another_filterable_tick_box_of_a_page_at_the_root()
    {
        $pages = $this->pages();
        $root = fn (string $field) => $this->row($pages, ['path' => '', 'menu_field' => $field]);
        $this->store([$this->row($pages, ['published_field' => $this->field($pages, 'published')])]);

        $this->assertProblem($this->row($pages, ['menu_field' => $this->field($pages, 'in_menu')]), 'Only pages of the model with no address can be put in the menu.');
        $this->assertProblem($root((string) Str::uuid()), 'Pick a tick box for the menu, or choose none.');
        $this->assertProblem($root($this->field($pages, 'title')), "\"Title\" can't be used for the menu. Pick a tick box.");
        $this->assertProblem($root($this->field($pages, 'flag')), 'Make "Flag" filterable in the builder so the menu can be read by it.');
        $this->assertProblem($root($this->field($pages, 'published')), 'Pick another box than the one that publishes the entry.');
        $this->assertProblem($root($this->field($pages, 'in_menu')), '"In the menu" is still being indexed. Try again in a minute, once the background work has run.');
    }

    public function test_the_order_of_a_list_needs_a_filterable_date_number_or_text_field()
    {
        $pages = $this->pages();
        $by = fn (string $field, array $more = []) => $this->row($pages, ['list' => true, 'order_field' => $field, ...$more]);
        [$date, $price, $due, $body] = array_map(fn (string $key) => $this->field($pages, $key), ['starts', 'price', 'due', 'body']);
        $this->store([$this->row($pages)]);

        $this->assertProblem($by((string) Str::uuid()), 'Pick a field for the order of the list, or leave it on newest first.');
        $this->assertProblem($by($body), "\"Body\" can't put a list in order. Pick a date, number or text field.");
        $this->assertProblem($by($due), 'Make "Due" filterable in the builder so the list can be put in order by it.');
        $this->assertProblem($by($date), '"Event date" is still being indexed. Try again in a minute, once the background work has run.');
        $this->assertProblem($this->row($pages, ['list' => true, 'hide_past' => true]), 'Choose a date to leave out what is over.');
        $this->assertProblem($by($price, ['hide_past' => true]), 'Choose a date to leave out what is over.');

        $read = function (array $row) {
            $this->store([$row]);
            $route = $this->settings()->routes()[0];

            return [$route->orderField, $route->orderDown, $route->hidePast];
        };
        $choices = ['order_down' => true, 'hide_past' => true];

        $this->assertSame([$date, true, true], $read($by($date, $choices)));
        // Only a date can be over.
        $this->assertSame([$price, true, false], $read($by($price, $choices)));
        // A field that no longer fits leaves the list newest first, and its address working.
        $this->assertSame([null, false, false], $read($by($due, $choices)));
        $this->assertSame([null, false, false], $read($by($body, $choices)));

        SchemaField::query()->where('id', $date)->delete();
        $this->assertSame([null, false, false], $read($by($date, $choices)));
    }

    public function test_a_row_whose_model_or_field_has_gone_is_left_out_when_read()
    {
        $pages = $this->pages();
        $posts = $this->pages('posts', 'Posts');
        $news = $this->pages('news', 'News');

        $this->store([
            $this->row($pages, ['path' => 'about']),
            $this->row($posts, ['path' => 'blog']),
            $this->row($news, ['path' => 'notes', 'title_field' => $this->field($news, 'summary')]),
            $this->row($news, ['path' => 'all']),
        ]);

        $this->assertCount(4, $this->settings()->routes());

        $pages->delete();
        $posts->update(['status' => SchemaModel::DELETING]);
        SchemaField::query()->where('id', $this->field($news, 'summary'))->delete();

        $this->assertSame(['all'], array_map(fn ($route) => $route->path, $this->settings()->routes()));
    }

    public function test_another_site_does_not_read_this_sites_table()
    {
        $pages = $this->pages();
        $other = $this->makeSite(Str::lower(Str::random(12)).'.test');

        $this->assertInvisibleAcrossSites(
            $this->site,
            $other,
            fn () => $this->store([$this->row($pages, ['path' => 'blog'])]),
            fn () => $this->settings()->routes(),
        );
    }

    private function settings(): FrontendSettings
    {
        return $this->app->make(FrontendSettings::class);
    }

    /**
     * Writes rows as they are, without the checks save() makes, so a test
     * of reading doesn't wait for fields to be indexed. Their models become
     * public too, or the rows would not be read.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function store(array $rows): void
    {
        $site = app(CurrentSite::class)->get();
        $site->update(['settings' => [...($site->settings ?? []), 'frontend' => ['routes' => $rows], 'public_access' => ['models' => $rows]]]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function assertProblem(array $row, string $message): void
    {
        $this->assertContains($message, $this->settings()->problems([$row])[0] ?? [], "Expected the problem: {$message}");
    }

    /**
     * A valid row for the model, with changes. Without a model the row
     * names fields that don't exist.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function row(?SchemaModel $model, array $changes = []): array
    {
        return [
            'model_id' => $model?->id ?? 0,
            'path' => 'blog',
            'slug_field' => $model ? $this->field($model, 'slug') : (string) Str::uuid(),
            'title_field' => $model ? $this->field($model, 'title') : (string) Str::uuid(),
            'list' => false,
            'home_slug' => null,
            'label' => 'Pages',
            ...$changes,
        ];
    }

    /**
     * The uuid of a model's field, by key.
     */
    private function field(SchemaModel $model, string $key): string
    {
        return SchemaField::query()->where('model_id', $model->id)->where('key', $key)->firstOrFail()->id;
    }

    /**
     * A model with slug (text, required, filterable), title, published and
     * in_menu (checkboxes, filterable), flag (checkbox), summary (text area),
     * plain (text, required), loose (text, filterable), body (rich text),
     * starts (date, filterable), price (number, filterable) and due (date).
     *
     * Not drained unless asked, so its filterable fields are still being
     * indexed when it returns.
     */
    private function pages(string $slug = 'pages', string $label = 'Pages', bool $drain = false): SchemaModel
    {
        $result = app(SchemaManager::class)->createModel(new ModelSchema($slug, $label, fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'in_menu', 'In the menu', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'flag', 'Flag', 'checkbox'),
            new FieldSpec((string) Str::uuid(), 'summary', 'Summary', 'textarea'),
            new FieldSpec((string) Str::uuid(), 'plain', 'Plain', 'text', required: true),
            new FieldSpec((string) Str::uuid(), 'loose', 'Loose', 'text', filterable: true),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'rich_text'),
            new FieldSpec((string) Str::uuid(), 'starts', 'Event date', 'datetime', filterable: true),
            new FieldSpec((string) Str::uuid(), 'price', 'Price', 'number', filterable: true),
            new FieldSpec((string) Str::uuid(), 'due', 'Due', 'datetime'),
        ]));

        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());

        if ($drain) {
            $this->drain();
        }

        return $result->model;
    }
}
