<?php

namespace Tests\Feature\Website;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Models\Role;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SchemaManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Frontend\ThemeManager;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * A saved entry shown as a page of the site before visitors can see it.
 */
class DraftPreviewTest extends TestCase
{
    use CrossSite, RefreshDatabase, UsesStarDust, WithWebsiteModule;

    private const BAR = 'Visitors can\'t see this page yet.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
        $this->loadWebsiteModule();
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_an_entry_is_previewed_by_whoever_may_view_it_and_by_nobody_else()
    {
        $this->useThemeWithABrokenTextBlock();
        $blocks = [['id' => 'aaaaaaaa', 'type' => 'text', 'data' => ['body' => '<p>Hello.</p>']]];
        $broken = 'This block (Text) could not be shown.';
        $entries = app(EntryManager::class);
        $pages = $this->model('pages');
        $posts = $this->model('posts');
        $notes = $this->model('notes');

        $home = $entries->create($pages, ['slug' => 'home', 'title' => 'Welcome', 'published' => 0]);
        $draft = $entries->create($pages, [
            'slug' => 'soon', 'title' => 'Opening soon', 'published' => 0,
            'body' => '<p>We open in May.</p><script>alert(1)</script>', 'content' => $blocks,
        ]);
        $about = $entries->create($pages, ['slug' => 'about', 'title' => 'About', 'published' => 1, 'content' => $blocks]);
        $gone = $entries->create($pages, ['slug' => 'gone', 'title' => 'Gone', 'published' => 0]);
        $note = $entries->create($notes, ['slug' => 'note', 'title' => 'Note', 'published' => 0]);
        $this->drain();

        $rows = [$this->row($pages, ['path' => '', 'home_slug' => 'home']), $this->row($posts, ['path' => 'blog'])];
        $this->site->update(['settings' => [
            'frontend' => ['routes' => $rows],
            // Notes are public and have no address of their own.
            'public_access' => ['models' => [...$rows, $this->row($notes)]],
        ]]);
        $entries->trash($pages, $entries->get($pages, $gone));

        $origin = 'http://'.$this->site->domains[0];
        $preview = fn (SchemaModel $model, int $entry) => $origin.route('frontend.preview', ['model' => $model, 'entry' => $entry], absolute: false);

        $this->get($preview($pages, $draft))->assertRedirectContains('/login');

        $this->actingAs($this->member(Role::builtIn(Role::EDITOR)));

        $response = $this->get($preview($pages, $draft))->assertOk()
            ->assertSee('Opening soon')
            ->assertSee('We open in May.')
            ->assertSee(self::BAR)
            ->assertSee($broken)
            ->assertDontSee('alert(1)', false)
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'same-origin')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertMatchesRegularExpression('/<body[^>]*><div role="status"/', (string) $response->getContent());

        // Beside the form there is no bar, and nothing else differs.
        $beside = $this->get($preview($pages, $draft).'?beside=1')->assertOk()
            ->assertSee('Opening soon')
            ->assertDontSee(self::BAR)
            ->assertSee($broken)
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        $this->assertStringContainsString('no-store', (string) $beside->headers->get('Cache-Control'));

        // The ordinary address answers this person as it answers everyone.
        $this->get($origin.'/soon')->assertNotFound();

        // A visitor only misses the block.
        $this->get($origin.'/about')->assertOk()->assertSee('About')->assertDontSee($broken);

        // The home page has its own template and no heading from the entry template.
        $this->get($preview($pages, $home))->assertOk()->assertSee('Welcome')->assertSee(self::BAR);

        $this->get($preview($pages, $about))->assertOk()
            ->assertSee('This is how the page looks to visitors now.')
            ->assertDontSee(self::BAR);

        $this->get($preview($pages, $gone))->assertNotFound();
        $this->get($preview($notes, $note))->assertNotFound();
        $this->get($preview($posts, $draft))->assertNotFound();

        // Someone who may view another model only.
        $role = Role::create(['tenant_id' => $this->site->id, 'name' => 'Notes only']);
        $role->syncModelAbilities([$notes->id => [Ability::ENTRIES_VIEW]]);
        $this->actingAs($this->member($role))->get($preview($pages, $draft))->assertForbidden();
        $this->get($preview($pages, $draft).'?beside=1')->assertForbidden();

        $other = $this->makeSite('other.test');
        $this->actingAs(User::factory()->installOwner()->create())
            ->get('http://'.$other->domains[0].route('frontend.preview', ['model' => $pages, 'entry' => $draft], absolute: false))
            ->assertNotFound();
    }

    private function useThemeWithABrokenTextBlock(): void
    {
        $files = new Filesystem;
        $root = sys_get_temp_dir().'/draft-preview-'.uniqid();
        $files->copyDirectory(base_path('themes/default'), "{$root}/default");
        $files->ensureDirectoryExists("{$root}/default/views/blocks");
        $files->put("{$root}/default/views/blocks/text.blade.php", '{{ $missing }}');
        $this->app->instance(ThemeManager::class, new ThemeManager($root, 'default'));
        $this->beforeApplicationDestroyed(fn () => $files->deleteDirectory($root));
    }

    private function member(Role $role): User
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    /**
     * A row of the address table, which also says that the model is public.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function row(SchemaModel $model, array $changes = []): array
    {
        $field = fn (string $key) => SchemaField::query()->where('model_id', $model->id)->where('key', $key)->sole()->id;

        return [
            'model_id' => $model->id,
            'path' => $model->slug,
            'slug_field' => $field('slug'),
            'title_field' => $field('title'),
            'published_field' => $field('published'),
            'list' => false,
            'home_slug' => null,
            'label' => $model->label,
            ...$changes,
        ];
    }

    private function model(string $slug): SchemaModel
    {
        return app(SchemaManager::class)->createModel(new ModelSchema($slug, Str::headline($slug), fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'rich_text'),
            new FieldSpec((string) Str::uuid(), 'content', 'Content', 'blocks'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
        ]))->model;
    }
}
