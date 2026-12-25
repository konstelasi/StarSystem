<?php

namespace Tests\Feature\Import;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryCheck;
use App\Entries\EntryChecks;
use App\Entries\EntryManager;
use App\Entries\EntryToCheck;
use App\Files\File;
use App\Import\WordPress\ImportRunner;
use App\Import\WordPress\ModelPlanner;
use App\Models\Role;
use App\Models\SchemaChange;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\Models\WordPressImport;
use App\Models\WordPressImportLink;
use App\Models\WordPressImportRow;
use App\Net\UrlGuard;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\Operations\RenameField;
use App\Schema\SchemaManager;
use App\StarDust\StarDustService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Modules\Frontend\FrontendRoute;
use Tests\Concerns\FakeUploads;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

class ImportRunnerTest extends TestCase
{
    use FakeUploads, RefreshDatabase, UsesStarDust, WithWebsiteModule;

    private function scanned(): WordPressImport
    {
        $import = WordPressImport::create([
            'created_by' => User::factory()->installOwner()->create()->id,
            'status' => WordPressImport::SCANNING,
            'file_name' => 'wordpress-export.xml',
            'path' => base_path('tests/Fixtures/wordpress-export.xml'),
        ]);
        app(ImportRunner::class)->step($import);

        $this->assertSame(WordPressImport::READY, $import->refresh()->status);

        return $import;
    }

    private function run_(WordPressImport $import): void
    {
        for ($i = 0; $i < 20 && $import->refresh()->isActive(); $i++) {
            app(ImportRunner::class)->step($import);
        }

        $this->assertFalse($import->isActive());
    }

    /**
     * @param  array<int, SchemaModel>  $models  Post type => model.
     * @param  list<string>  $hosts
     */
    private function begin(WordPressImport $import, array $models, array $hosts = []): void
    {
        $types = [];

        foreach ($models as $type => $model) {
            $types[$type] = ['model_id' => $model->id, 'mapping' => ModelPlanner::ownMapping()];
        }

        if ($hosts === []) {
            $import->rows()->where('kind', WordPressImportRow::MEDIA)->update(['state' => WordPressImportRow::IGNORED]);
        }

        $import->update(['status' => WordPressImport::IMPORTING, 'options' => ['types' => $types, 'hosts' => $hosts]]);
        $this->run_($import);
    }

    public function test_posts_and_pages_become_entries_once_and_undo_trashes_them()
    {
        Storage::fake('files');
        Http::fake(['*' => Http::response($this->pngBytes())]);
        $this->app->instance(UrlGuard::class, new UrlGuard(fn () => ['93.184.216.34']));

        $posts = app(ModelPlanner::class)->create('posts', 'Posts', null)->model;
        $pages = app(ModelPlanner::class)->create('pages', 'Pages', null)->model;
        $this->assertNotNull($posts);
        $this->assertNotNull($pages);
        $models = ['post' => $posts, 'page' => $pages];

        // For whoever writes the next post by hand.
        $this->assertSame($posts->fields->firstWhere('key', 'title')?->id, $posts->fields->firstWhere('key', 'slug')?->settings['fill_from'] ?? null);

        $import = $this->scanned();
        $this->begin($import, $models, ['old.example.com']);

        $this->assertSame(WordPressImport::DONE, $import->status);
        $this->assertSame(0, $import->rows()->where('state', WordPressImportRow::FAILED)->count(), (string) json_encode($import->rows()->pluck('notes')));

        $entries = app(EntryManager::class);
        $file = File::query()->sole();
        $this->assertSame('The office', $file->alt);

        $rows = collect($entries->page($posts)->rows)->keyBy(fn ($entry) => $entry->fields['title']);
        $hello = $rows['Hello world']->fields;
        $this->assertSame('hello-world', $hello['slug']);
        $this->assertEquals(1, $hello['published']);
        $this->assertSame('Rina Wati', $hello['author']);
        $this->assertSame('News', $hello['categories']);
        $this->assertSame('Launch', $hello['tags']);
        $this->assertSame($file->uuid, $hello['featured_image']);
        $this->assertStringContainsString("/files/{$file->uuid}/", $hello['content']);
        $this->assertStringNotContainsString('alert', $hello['content']);

        $secret = $rows['Secret']->fields;
        $this->assertSame('hello-world-11', $secret['slug']);
        $this->assertEquals(0, $secret['published']);
        $pageIds = collect($entries->page($pages)->rows)->mapWithKeys(fn ($entry) => [$entry->fields['slug'] => $entry->id]);
        $this->assertEquals(0, collect($entries->page($pages)->rows)->firstWhere('fields.title', 'About')->fields['published']);

        // Where each post was is remembered, so an old link leads to it and not
        // to another one with the same last part. An address that is only a
        // question, as a draft's is, is left out.
        $remembered = fn () => DB::table('ss_old_addresses')->where('tenant_id', $this->site->id)->whereNull('target')->pluck('entry_id', 'path')->all();
        $this->assertEquals([
            'services/team' => $pageIds['team'],
            'about/team' => $pageIds['team-16'],
            '2024/05/my_post' => $rows['My post']->id,
        ], $remembered());

        // The same export again adds nothing.
        $again = $this->scanned();
        $this->begin($again, $models, ['old.example.com']);
        $this->assertSame(7, $again->rows()->where('state', WordPressImportRow::SKIPPED)->count());
        $this->assertCount(3, $entries->page($posts)->rows);
        $this->assertCount(3, $remembered());
        $this->assertSame(1, File::query()->count());

        // A request that died after writing an entry doesn't write it twice.
        // What the owner has written for an address stays.
        DB::table('ss_old_addresses')->where('path', 'about/team')->update(['target' => '/contact', 'model_id' => null, 'entry_id' => null]);
        WordPressImportLink::query()->whereIn('wp_id', [13, 16])->update(['entry_id' => null]);
        $third = $this->scanned();
        $this->begin($third, $models);
        $this->assertCount(3, $entries->page($pages)->rows);
        $this->assertSame('/contact', DB::table('ss_old_addresses')->where('path', 'about/team')->value('target'));
        $this->assertNotNull(WordPressImportLink::query()->where('wp_id', 13)->value('entry_id'));

        $import->update(['status' => WordPressImport::UNDOING]);
        $this->run_($import);

        $this->assertSame(WordPressImport::UNDONE, $import->status);
        $this->drain();
        $this->assertSame([], $entries->page($posts)->rows);
        $this->assertCount(3, $entries->page($posts, trashed: true)->rows);
        $this->assertSame(1, File::query()->count());
    }

    public function test_the_text_of_a_post_fills_a_blocks_field()
    {
        $specs = [];

        foreach (ModelPlanner::SOURCES as $key => $source) {
            $type = $key === 'content' ? 'blocks' : $source['type'];
            $specs[] = new FieldSpec((string) Str::uuid(), $key, $source['label'], $type, filterable: $source['filterable']);
        }

        $posts = app(SchemaManager::class)->createModel(new ModelSchema('posts', 'Posts', fields: $specs))->model;
        $this->assertNotNull($posts);
        $this->assertSame([], ModelPlanner::problems($posts, ModelPlanner::ownMapping()));
        $entries = app(EntryManager::class);
        $rows = fn () => collect($entries->page($posts)->rows)->keyBy(fn ($entry) => $entry->fields['title']);

        $this->begin($this->scanned(), ['post' => $posts]);
        $first = $rows()->count();
        $blocks = $rows()['Hello world']->fields['content'];

        $this->assertSame(['text'], array_column($blocks, 'type'));
        $this->assertStringContainsString('<p>', $blocks[0]['data']['body']);

        // The same file again changes nothing.
        $this->begin($this->scanned(), ['post' => $posts]);
        $this->assertCount($first, $rows());
        $this->assertSame(1, $entries->version($rows()['Hello world']));
    }

    public function test_a_request_that_died_leaves_one_entry_where_addresses_are_checked()
    {
        $this->loadWebsiteModule();
        $posts = app(ModelPlanner::class)->create('posts', 'Posts', null)->model;
        $this->assertNotNull($posts);
        $this->drain();

        $field = fn (string $key) => SchemaField::query()->where('model_id', $posts->id)->where('key', $key)->firstOrFail()->id;
        $rows = [[
            ...(new FrontendRoute($posts->id, 'blog', $field('slug'), $field('title'), false, null, $posts->label))->toArray(),
            'published_field' => $field('published'),
        ]];
        $this->site->update(['settings' => ['frontend' => ['routes' => $rows], 'public_access' => ['models' => $rows]]]);

        $import = $this->scanned();
        $this->begin($import, ['post' => $posts]);
        $this->drain();

        $entries = app(EntryManager::class);
        $slugs = fn () => collect($entries->page($posts)->rows)->pluck('fields.slug')->sort()->values()->all();
        $this->assertSame(['hello-world', 'hello-world-11', 'my-post'], $slugs());

        // The request died between writing the entry and noting its id.
        $link = WordPressImportLink::query()->where('wp_id', 10)->sole();
        $entryId = $link->entry_id;
        $link->update(['entry_id' => null]);
        $import->rows()->where('wp_id', 10)->update(['state' => WordPressImportRow::WAITING, 'attempts' => 1]);
        $import->update(['status' => WordPressImport::IMPORTING]);
        $this->run_($import);

        $this->assertSame(['hello-world', 'hello-world-11', 'my-post'], $slugs());
        $this->assertSame($entryId, $link->refresh()->entry_id);
    }

    public function test_posts_wait_for_a_rename_that_was_only_half_recorded()
    {
        $posts = app(ModelPlanner::class)->create('posts', 'Posts', null)->model;
        $this->assertNotNull($posts);
        $this->drain();

        $content = $posts->fields()->where('key', 'content')->firstOrFail();
        $rename = new RenameField($content->id, $content->stardust_field_id, 'Content', 'content', 'text');
        SchemaChange::create(['batch' => (string) Str::uuid(), 'model_id' => $posts->id, 'op' => 'rename', 'field_id' => $content->id, 'payload' => $rename->payload(), 'status' => SchemaChange::FAILED]);
        app(StarDustService::class)->renameField($posts->stardust_model_id, $content->stardust_field_id, 'text');
        $this->drain();

        $import = $this->scanned();
        $this->begin($import, ['post' => $posts]);

        $failed = $import->rows()->where('state', WordPressImportRow::FAILED)->get();
        $this->assertCount(3, $failed);
        $this->assertStringContainsString('model builder', $failed[0]->notes[0]);
        $this->assertSame([], app(EntryManager::class)->page($posts)->rows);
    }

    public function test_a_post_waits_while_another_save_of_its_model_is_checked()
    {
        $posts = app(ModelPlanner::class)->create('posts', 'Posts', null)->model;
        $this->assertNotNull($posts);
        app(EntryChecks::class)->add('nothing', new class implements EntryCheck
        {
            public function problems(EntryToCheck $entry): array
            {
                return [];
            }
        });
        $lock = Cache::lock("entry-checks:{$posts->id}", 60);
        $this->assertTrue($lock->get());
        Sleep::fake(syncWithCarbon: true);

        $import = $this->scanned();
        $import->rows()->where('kind', WordPressImportRow::MEDIA)->update(['state' => WordPressImportRow::IGNORED]);
        $import->update(['status' => WordPressImport::IMPORTING, 'options' => [
            'types' => ['post' => ['model_id' => $posts->id, 'mapping' => ModelPlanner::ownMapping()]], 'hosts' => [],
        ]]);
        app(ImportRunner::class)->step($import, 0);

        $row = $import->rows()->where('wp_id', 10)->sole();
        $this->assertSame([WordPressImportRow::WAITING, 0], [$row->state, $row->attempts]);
        $this->assertSame([], app(EntryManager::class)->page($posts)->rows);

        $lock->release();
        $this->run_($import);

        $this->assertCount(3, app(EntryManager::class)->page($posts)->rows);
    }

    public function test_someone_who_may_not_publish_brings_nothing_into_a_model_where_all_is_public()
    {
        config(['starsystem.multisite' => true]);
        $posts = app(ModelPlanner::class)->create('posts', 'Posts', null)->model;
        $this->assertNotNull($posts);
        $this->site->update(['settings' => ['public_access' => ['models' => [['model_id' => $posts->id, 'published_field' => null]]]]]);

        $role = Role::create(['tenant_id' => $this->site->id, 'name' => 'Importer']);
        $role->syncAbilities([Ability::IMPORT_RUN, Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE]);
        $person = User::factory()->create();
        SiteUser::query()->where('user_id', $person->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        // The choice is refused, and so is each post of an import already going.
        $import = $this->scanned();
        $this->actingAs($person)->post('http://'.$this->site->domains[0].route('admin.import.start', $import, absolute: false), [
            'types' => [['type' => 'post', 'model_id' => $posts->id, 'mapping' => ['title' => 'title']]], 'media' => false, 'hosts' => [],
        ])->assertSessionHasErrors('import');

        $import->update(['created_by' => $person->id]);
        $this->begin($import, ['post' => $posts]);
        $failed = $import->rows()->where('state', WordPressImportRow::FAILED)->get();
        $this->assertCount(3, $failed);
        $this->assertStringContainsString('may not publish', $failed[0]->notes[0]);
        $this->assertSame([], app(EntryManager::class)->page($posts)->rows);
    }
}
