<?php

namespace Tests\Feature\Import;

use App\Access\SiteAccess;
use App\Import\WordPress\AbandonedImports;
use App\Import\WordPress\ImportFolder;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use App\Models\WordPressImport;
use App\Models\WordPressImportRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

class ImportControllerTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->asSite($this->defaultSite());
        $this->storage = sys_get_temp_dir().'/ss-import-'.bin2hex(random_bytes(6));
        $this->app->useStoragePath($this->storage);
        File::ensureDirectoryExists($this->storage.'/framework/views');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    private function memberAs(string $role): User
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn($role)->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    private function export(): UploadedFile
    {
        $copy = (string) tempnam(sys_get_temp_dir(), 'ss-wxr-');
        copy(base_path('tests/Fixtures/wordpress-export.xml'), $copy);

        return new UploadedFile($copy, 'old-site.xml', 'text/xml', null, true);
    }

    public function test_only_a_role_that_may_import_reaches_it()
    {
        $this->get(route('admin.import.index'))->assertRedirect(route('login'));
        $this->actingAs($this->memberAs(Role::EDITOR))->get(route('admin.import.index'))->assertForbidden();
        $this->actingAs($this->memberAs(Role::ADMINISTRATOR))->get(route('admin.import.index'))->assertOk();
    }

    public function test_an_upload_is_read_shown_and_can_be_forgotten()
    {
        $this->actingAs($this->memberAs(Role::ADMINISTRATOR));

        $this->post(route('admin.import.store'), ['file' => $this->export()])->assertSessionHasNoErrors();
        $import = WordPressImport::query()->sole();
        $path = (string) $import->path;
        $this->assertFileExists($path);

        $this->postJson(route('admin.import.step', $import))->assertOk()->assertJson(['status' => WordPressImport::READY]);
        $this->assertFileDoesNotExist($path);

        $this->get(route('admin.import.show', $import))->assertInertia(fn (Assert $page) => $page
            ->component('admin/import/Show')
            ->where('summary.types.0.type', 'page')
            ->where('summary.types.0.count', 3)
            ->where('summary.types.0.slug', 'pages')
            ->where('summary.media', 1));

        $this->delete(route('admin.import.destroy', $import))->assertRedirect(route('admin.import.index'));
        $this->assertSame(0, WordPressImport::query()->count());
        $this->assertSame(0, WordPressImportRow::query()->count());
    }

    public function test_a_file_that_is_not_an_export_is_refused_and_not_kept()
    {
        $this->actingAs($this->memberAs(Role::ADMINISTRATOR));

        $this->post(route('admin.import.store'), ['file' => UploadedFile::fake()->createWithContent('a.xml', '<html></html>')])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, WordPressImport::query()->count());
        $this->assertSame([], glob(app(ImportFolder::class)->path().'/*'));
    }

    public function test_a_placed_file_is_picked_by_its_listed_name_only()
    {
        $this->actingAs($this->memberAs(Role::ADMINISTRATOR));
        $folder = app(ImportFolder::class)->path();
        copy(base_path('tests/Fixtures/wordpress-export.xml'), $folder.'/placed.xml');

        $this->post(route('admin.import.pick'), ['name' => '../../../../.env'])->assertSessionHasErrors('file');
        $this->post(route('admin.import.pick'), ['name' => 'placed.xml'])->assertSessionHasNoErrors();

        // The schedule takes over once no browser has moved it for a while.
        $import = WordPressImport::query()->sole();
        app(AbandonedImports::class)->step();
        $this->assertSame(WordPressImport::SCANNING, $import->refresh()->status);

        $this->travel(3)->minutes();
        app(AbandonedImports::class)->step();
        $this->assertSame(WordPressImport::READY, $import->refresh()->status);
        $this->assertFileExists($folder.'/placed.xml');
    }

    public function test_a_start_is_checked_before_anything_is_made()
    {
        $this->actingAs($this->memberAs(Role::ADMINISTRATOR));
        $this->post(route('admin.import.store'), ['file' => $this->export()]);
        $import = WordPressImport::query()->sole();
        $this->postJson(route('admin.import.step', $import));

        $start = fn (array $data) => $this->post(route('admin.import.start', $import), ['types' => [], 'media' => false, 'hosts' => [], ...$data]);

        $start([])->assertSessionHasErrors('import');
        $start(['types' => [['type' => 'product', 'slug' => 'products', 'label' => 'Products']]])->assertSessionHasErrors('import');
        $start(['types' => [['type' => 'post', 'model_id' => 999999]]])->assertSessionHasErrors('import');
        $start(['media' => true, 'hosts' => ['elsewhere.example.com']])->assertSessionHasErrors('import');

        $this->assertSame(WordPressImport::READY, $import->refresh()->status);

        // A second click while the first is still making the models.
        Cache::lock("wp-import-start:{$import->id}", 60)->get();
        $start([])->assertStatus(409);
    }

    public function test_a_refused_name_is_said_plainly_and_on_its_own_box()
    {
        $this->actingAs($this->memberAs(Role::ADMINISTRATOR));
        $this->post(route('admin.import.store'), ['file' => $this->export()]);
        $import = WordPressImport::query()->sole();
        $this->postJson(route('admin.import.step', $import));

        $start = fn (string $slug, string $label) => $this->post(route('admin.import.start', $import), [
            'types' => [['type' => 'post', 'slug' => $slug, 'label' => $label]], 'media' => false, 'hosts' => [],
        ]);

        $start('My Blog', str_repeat('a', 101))->assertSessionHasErrors([
            'types.0.slug' => 'Use small letters, digits, dashes and underscores, starting with a letter.',
            'types.0.label' => 'Use a name of at most 100 characters.',
        ]);
        $start(str_repeat('a', 65), 'Blog')->assertSessionHasErrors(['types.0.slug' => 'Use an address name of at most 64 characters.']);
    }

    public function test_another_sites_import_is_not_found()
    {
        $other = $this->makeSite('other.test');
        $this->asSite($other);
        $import = WordPressImport::create(['status' => WordPressImport::DONE, 'file_name' => 'theirs.xml']);

        $this->asSite($this->defaultSite());
        $this->actingAs($this->memberAs(Role::ADMINISTRATOR));

        $this->get(route('admin.import.show', $import->id))->assertNotFound();
        $this->post(route('admin.import.undo', $import->id))->assertNotFound();
        $this->delete(route('admin.import.destroy', $import->id))->assertNotFound();
    }
}
