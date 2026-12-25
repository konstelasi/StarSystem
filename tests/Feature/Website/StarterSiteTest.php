<?php

namespace Tests\Feature\Website;

use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Models\Role;
use App\Models\SchemaChange;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SchemaDiff;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The starter site the dashboard offers, as one scenario from the offer to the
 * pages a visitor reaches.
 */
class StarterSiteTest extends TestCase
{
    use CrossSite, RefreshDatabase, UsesStarDust, WithWebsiteModule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();
    }

    /**
     * StarDust commits on its own connection, so the work a test queues
     * outlives its rollback. Finishing it keeps later ticks idle.
     */
    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_an_empty_site_becomes_a_website_on_one_click()
    {
        config(['starsystem.multisite' => true]);
        $this->site->update(['name' => 'Toko <Roti>']);

        $viewer = User::factory()->create();
        SiteUser::query()->where('user_id', $viewer->id)->update(['role_id' => Role::builtIn(Role::VIEWER)->id]);
        app(SiteAccess::class)->forget();

        $this->actingAs($viewer);
        $this->assertSame([], $this->parts());
        $this->post($this->address('/admin/pages/frontend/start'))->assertForbidden();
        $this->delete($this->address('/admin/pages/frontend/start'))->assertForbidden();

        $owner = User::factory()->installOwner()->create();
        $this->actingAs($owner);
        $this->assertSame('offer', $this->parts()[0]['props']['state']);

        // A model named news stands in the way, so the run stops after Pages.
        $this->site->update(['settings' => [...($this->site->settings ?? []), 'frontend' => ['start' => ['state' => 'working']]]]);
        $blocker = app(SchemaManager::class)->createModel(new ModelSchema('old-news', 'Old news', fields: [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
        ]))->model;
        // Renamed behind the builder's back, so StarDust doesn't know the name.
        SchemaModel::query()->whereKey($blocker->id)->update(['slug' => 'news']);

        $this->start()->assertSessionHasErrors('start');
        $this->assertSame(['news', 'pages'], $this->slugs());
        $this->assertSame('working', $this->parts()[0]['props']['state']);

        // With the way clear it carries on, without a second Pages.
        SchemaModel::query()->whereKey($blocker->id)->update(['slug' => 'old-news']);

        for ($round = 0; $round < 8 && $this->state() === 'working'; $round++) {
            $this->start()->assertSessionHasNoErrors();
            $this->drain();
        }

        $this->assertSame('done', $this->state());
        $this->assertSame(['news', 'old-news', 'pages'], $this->slugs());

        $part = $this->parts()[0]['props'];
        $this->assertStringContainsString('/entries/', $part['contact_url']);
        $this->assertStringEndsWith('/entries/create', $part['news_url']);
        // The Contact page is a draft, so the form on it can't be found yet.
        $this->assertSame('contact', $this->parts()[1]['props']['page']);

        $pages = SchemaModel::query()->where('slug', 'pages')->firstOrFail();
        $entries = app(EntryManager::class);

        $this->visit('/')->assertOk()->assertSee('<h1>Welcome to Toko &lt;Roti&gt;</h1>', false)->assertDontSee('<h1>Welcome</h1>', false)->assertDontSee('<Roti>', false)->assertDontSee('In the menu');
        $this->visit('/news')->assertOk();
        $this->visit('/about')->assertNotFound();

        $about = $this->site->refresh()->settings['frontend']['start']['entries']['about'];
        $entries->update($pages, $about, [...$entries->normalizeFields($pages, $entries->get($pages, $about)->fields), 'published' => 1]);
        $this->visit('/about')->assertOk()->assertSee('<a href="'.$this->address('/about').'" aria-current="page">About</a>', false);

        // The Contact page has the contact form once it is online.
        $contact = $this->site->refresh()->settings['frontend']['start']['entries']['contact'];
        $entries->update($pages, $contact, [...$entries->normalizeFields($pages, $entries->get($pages, $contact)->fields), 'published' => 1]);
        $this->visit('/contact')->assertOk()->assertSee('<input type="hidden" name="page" value="contact">', false);

        // A finished one adds nothing, and Close puts the message away.
        $this->start()->assertSessionHasNoErrors();
        $this->assertCount(3, $entries->page($pages, null)->rows);
        $this->delete($this->address('/admin/pages/frontend/start'))->assertRedirect();
        $this->assertSame([], $this->parts());

        $other = $this->makeSite(Str::lower(Str::random(12)).'.test', 'Other site');
        $this->get('http://'.$other->domains[0].'/about')->assertNotFound();
        $this->assertNull($other->refresh()->settings['frontend'] ?? null);
    }

    public function test_what_visitors_read_is_in_the_language_of_the_site()
    {
        config(['starsystem.multisite' => true]);
        $this->site->update(['name' => 'Toko <Roti>', 'locale' => 'id']);
        $this->actingAs($owner = User::factory()->installOwner()->create());

        for ($round = 0; $round < 8 && in_array($this->state(), [null, 'working'], true); $round++) {
            $this->start()->assertSessionHasNoErrors();
            $this->drain();
        }

        $this->assertSame('done', $this->state());
        $this->visit('/')->assertOk()->assertSee('<h1>Selamat datang di Toko &lt;Roti&gt;</h1>', false);

        $pages = SchemaModel::query()->where('slug', 'pages')->firstOrFail();
        $entries = app(EntryManager::class);
        $contact = $this->site->refresh()->settings['frontend']['start']['entries']['contact'];
        $entries->update($pages, $contact, [...$entries->normalizeFields($pages, $entries->get($pages, $contact)->fields), 'published' => 1]);
        $this->visit('/kontak')->assertOk()->assertSee('<input type="hidden" name="page" value="kontak">', false);

        // The summary stands in the list and opens the article, without a label.
        $news = SchemaModel::query()->where('slug', 'news')->firstOrFail();
        $this->assertSame('News', $news->label);
        $entries->create($news, $entries->normalizeFields($news, ['title' => 'Promo', 'address' => 'promo', 'summary' => 'Diskon akhir tahun.', 'published' => true]), $owner->id);
        $this->visit('/berita')->assertOk()->assertSee('<h1>Berita</h1>', false)->assertSee('<p>Diskon akhir tahun.</p>', false);
        $this->visit('/berita/promo')->assertOk()->assertSee('Diskon akhir tahun.')->assertDontSee('Summary');
        $this->assertStringNotContainsString('Summary', (string) $this->visit('/berita/promo.md')->assertOk()->getContent());
    }

    public function test_rounds_the_host_cut_off_are_finished_by_the_next_ones()
    {
        config(['starsystem.multisite' => true]);
        $this->actingAs(User::factory()->installOwner()->create());
        $schema = app(SchemaManager::class);

        // One stop came after News was made, with its fields noted and not yet added.
        $empty = new ModelSchema('news', 'News', group: 'Website');
        $news = $schema->createModel($empty)->model;
        $fields = new ModelSchema('news', 'News', group: 'Website', fields: [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'address', 'Address', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
        ]);
        $batch = (string) Str::uuid();

        foreach (app(SchemaDiff::class)->diff($empty, $fields)->operations as $operation) {
            SchemaChange::create(['batch' => $batch, 'model_id' => $news->id, 'op' => $operation->kind(), 'field_id' => $operation->fieldUuid(), 'payload' => $operation->payload()]);
        }

        // Another came before the id of Pages was noted, and before it had a field.
        $schema->createModel(new ModelSchema('pages', 'Pages', group: 'Website'));
        $this->site->update(['settings' => [...($this->site->settings ?? []), 'frontend' => ['start' => ['state' => 'working', 'news' => $news->id, 'making' => 'pages']]]]);

        for ($round = 0; $round < 8 && $this->state() === 'working'; $round++) {
            $this->start()->assertSessionHasNoErrors();
            $this->drain();
        }

        $this->assertSame('done', $this->state());
        $this->assertSame(['news', 'pages'], $this->slugs());
        $this->assertArrayNotHasKey('making', $this->site->refresh()->settings['frontend']['start']);
        $this->visit('/')->assertOk()->assertSee('Welcome to ', false);
        $this->visit('/news')->assertOk();
    }

    public function test_a_run_that_began_with_rich_text_pages_is_finished_with_them()
    {
        config(['starsystem.multisite' => true]);
        $this->actingAs(User::factory()->installOwner()->create());
        $pages = app(SchemaManager::class)->createModel(new ModelSchema('pages', 'Pages', group: 'Website', fields: [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'address', 'Address', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'rich_text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'in_menu', 'In the menu', 'checkbox', filterable: true),
        ]))->model;
        $this->site->update(['name' => 'Tom & Ann', 'settings' => [...($this->site->settings ?? []), 'frontend' => ['start' => ['state' => 'working', 'pages' => $pages->id]]]]);

        for ($round = 0; $round < 8 && $this->state() === 'working'; $round++) {
            $this->start()->assertSessionHasNoErrors();
            $this->drain();
        }

        $this->assertSame('done', $this->state());
        $this->visit('/')->assertOk()->assertSee('<h1>Welcome</h1>', false)->assertSee('<p>Welcome to Tom &amp; Ann.</p>', false);
    }

    private function start(): TestResponse
    {
        return $this->post($this->address('/admin/pages/frontend/start'));
    }

    private function state(): ?string
    {
        return $this->site->refresh()->settings['frontend']['start']['state'] ?? null;
    }

    /**
     * @return list<string>
     */
    private function slugs(): array
    {
        return SchemaModel::query()->orderBy('slug')->pluck('slug')->all();
    }

    /**
     * What modules added to the dashboard.
     *
     * @return list<array<string, mixed>>
     */
    private function parts(): array
    {
        return $this->get($this->address('/dashboard'))->assertOk()->inertiaProps('hookSlots.dashboard');
    }

    private function visit(string $path): TestResponse
    {
        return $this->get($this->address($path));
    }

    private function address(string $path): string
    {
        return 'http://'.$this->site->domains[0].($path === '/' ? '' : $path);
    }
}
