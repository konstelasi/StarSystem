<?php

namespace Tests\Feature\Import;

use App\Entries\EntryManager;
use App\Files\File;
use App\Import\WordPress\ImportRunner;
use App\Import\WordPress\ModelPlanner;
use App\Import\WordPress\UrlGuard;
use App\Models\SchemaModel;
use App\Models\User;
use App\Models\WordPressImport;
use App\Models\WordPressImportLink;
use App\Models\WordPressImportRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakeUploads;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

class ImportRunnerTest extends TestCase
{
    use FakeUploads, RefreshDatabase, UsesStarDust;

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
        $this->assertEquals(0, $entries->page($pages)->rows[0]->fields['published']);

        // The same export again adds nothing.
        $again = $this->scanned();
        $this->begin($again, $models, ['old.example.com']);
        $this->assertSame(4, $again->rows()->where('state', WordPressImportRow::SKIPPED)->count());
        $this->assertCount(2, $entries->page($posts)->rows);
        $this->assertSame(1, File::query()->count());

        // A request that died after writing an entry doesn't write it twice.
        WordPressImportLink::query()->where('wp_id', 13)->update(['entry_id' => null]);
        $third = $this->scanned();
        $this->begin($third, $models);
        $this->assertCount(1, $entries->page($pages)->rows);
        $this->assertNotNull(WordPressImportLink::query()->where('wp_id', 13)->value('entry_id'));

        $import->update(['status' => WordPressImport::UNDOING]);
        $this->run_($import);

        $this->assertSame(WordPressImport::UNDONE, $import->status);
        $this->drain();
        $this->assertSame([], $entries->page($posts)->rows);
        $this->assertCount(2, $entries->page($posts, trashed: true)->rows);
        $this->assertSame(1, File::query()->count());
    }
}
