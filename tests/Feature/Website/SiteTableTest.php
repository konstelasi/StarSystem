<?php

namespace Tests\Feature\Website;

use App\Activity\ActivityAction;
use App\Models\Activity;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\Site;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The Website page's address table, which needs models whose fields StarDust
 * has indexed. One scenario, because a StarDust test costs set-up and a drain
 * however small.
 */
class SiteTableTest extends TestCase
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

    public function test_the_address_table_is_saved_or_refused_as_a_whole()
    {
        config(['starsystem.multisite' => true]);

        $result = app(SchemaManager::class)->createModel(new ModelSchema('posts', 'Posts', fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'rich_text'),
        ]));
        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());
        $posts = $result->model;

        $this->drain();

        $slug = $this->field($posts, 'slug');
        $title = $this->field($posts, 'title');
        $row = ['model_id' => $posts->id, 'path' => 'blog', 'slug_field' => $slug, 'title_field' => $title, 'list' => true, 'home_slug' => null, 'label' => 'Journal', 'description_field' => null, 'image_field' => null, 'menu_field' => null, 'order_field' => null, 'order_down' => false, 'hide_past' => false];

        $admin = User::factory()->installOwner()->create();
        $this->actingAs($admin);

        // The page offers the model and says which fields are ready.
        $this->get($this->page())
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('props.models', 1)
                ->where('props.models.0.public', false)
                ->where('props.models.0.label', 'Posts')
                ->where('props.models.0.fields.0', ['uuid' => $slug, 'label' => 'Slug', 'type' => 'text', 'filterable' => true, 'required' => true, 'indexed' => true])
                ->where('props.models.0.fields.2.indexed', true)
                ->where('props.models.0.fields.3.filterable', false)
                ->where('props.models.0.fields.3.indexed', false)
                ->where('props.routes', [])
            );

        // A private model can't be given an address.
        $this->put($this->url('frontend.site.update'), ['theme' => '', 'routes' => [$row]])
            ->assertSessionHasErrors(['routes.0' => "This model isn't public yet. Make it public under Public access first. That also opens every field of its published entries to outside apps."]);

        $this->assertNull($this->site->refresh()->settings['frontend'] ?? null);
        $this->assertNull($this->site->settings['public_access'] ?? null);

        app(PublicAccess::class)->put(new PublicModel($posts->id, null));

        // A table with a problem is refused, row by row, and nothing of it is saved, the theme included.
        $this->put($this->url('frontend.site.update'), ['theme' => 'default', 'routes' => [$row, [...$row, 'path' => 'login', 'model_id' => 999999]]])
            ->assertSessionHasErrors(['routes.1' => "This model doesn't exist or is being deleted."]);

        $this->put($this->url('frontend.site.update'), ['theme' => '', 'routes' => [[...$row, 'path' => 'login']]])
            ->assertSessionHasErrors(['routes.0' => 'This address is used by StarSystem. Pick another.']);

        // The description is text and the picture is a file.
        $this->put($this->url('frontend.site.update'), ['theme' => '', 'routes' => [[...$row, 'description_field' => $this->field($posts, 'published'), 'image_field' => $this->field($posts, 'body')]]])
            ->assertSessionHasErrors(['routes.0' => 'Pick a text, text area or rich text field for the description, or leave it on automatic. Pick a file field for the picture, or leave it on automatic.']);

        $this->assertNull($this->site->refresh()->settings['frontend'] ?? null);

        // A good table is saved, and the change is logged with the addresses.
        $this->put($this->url('frontend.site.update'), ['theme' => '', 'routes' => [$row]])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Site saved.');

        // MySQL 8 re-sorts the keys of a JSON column, so compare without key order.
        $this->assertEquals([$row], $this->site->refresh()->settings['frontend']['routes']);
        $this->assertSame(['addresses' => ['/blog']], Activity::query()->where('action', ActivityAction::SITE_UPDATED)->latest('id')->firstOrFail()->properties);

        $this->get($this->page())->assertInertia(fn (Assert $page) => $page
            ->where('props.routes.0.path', 'blog')
            ->where('props.routes.0.label', 'Journal')
            ->where('props.models.0.public', true));

        // A chosen field that has gone since is back on automatic, and the address works on.
        $settings = $this->site->settings;
        $settings['frontend']['routes'][0] = [...$row, 'description_field' => $this->field($posts, 'body'), 'image_field' => (string) Str::uuid()];
        $this->site->update(['settings' => $settings]);
        $this->get($this->page())->assertInertia(fn (Assert $page) => $page
            ->where('props.routes.0.description_field', $this->field($posts, 'body'))
            ->where('props.routes.0.image_field', null));

        // A model made private keeps its row, on the page and through a save.
        app(PublicAccess::class)->forget($posts->id);
        $this->get($this->page())->assertInertia(fn (Assert $page) => $page
            ->where('props.routes.0.path', 'blog')
            ->where('props.models.0.public', false));
        $this->put($this->url('frontend.site.update'), ['theme' => '', 'routes' => [[...$row, 'path' => 'news']]])->assertSessionHasNoErrors();
        $this->assertSame('news', $this->site->refresh()->settings['frontend']['routes'][0]['path']);

        // Removing the address leaves the model as public as it was.
        app(PublicAccess::class)->put(new PublicModel($posts->id, null));
        $this->put($this->url('frontend.site.update'), ['theme' => '', 'routes' => []])->assertSessionHasNoErrors();
        $this->assertSame([], $this->site->refresh()->settings['frontend']['routes']);
        $this->assertCount(1, $this->site->settings['public_access']['models']);
        $this->assertSame(['addresses' => []], Activity::query()->where('action', ActivityAction::SITE_UPDATED)->latest('id')->firstOrFail()->properties);

        // Another site does not see this site's models or table.
        $this->put($this->url('frontend.site.update'), ['theme' => '', 'routes' => [$row]])->assertSessionHasNoErrors();
        $other = $this->makeSite(Str::lower(Str::random(12)).'.test', 'Other site');

        $this->get($this->page($other))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('props.routes', [])->where('props.models', []));

        $this->put($this->url('frontend.site.update', $other), ['theme' => '', 'routes' => [$row]])
            ->assertSessionHasErrors(['routes.0' => "This model doesn't exist or is being deleted."]);
    }

    private function field(SchemaModel $model, string $key): string
    {
        return SchemaField::query()->where('model_id', $model->id)->where('key', $key)->firstOrFail()->id;
    }

    private function page(?Site $site = null): string
    {
        return 'http://'.($site ?? $this->site)->domains[0].'/admin/pages/frontend/site';
    }

    private function url(string $route, ?Site $site = null): string
    {
        return 'http://'.($site ?? $this->site)->domains[0].route($route, absolute: false);
    }
}
