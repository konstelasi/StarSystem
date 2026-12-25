<?php

namespace Tests\Feature\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Models\Role;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\Concerns\CrossSite;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

class ModelTransferTest extends TestCase
{
    use CrossSite, ManagesTestModels, RefreshDatabase, UsesStarDust;

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
    }

    public function test_guests_cannot_export_or_import()
    {
        $model = $this->create('articles', 'Articles');

        $this->get($this->url('admin.models.export', ['model' => $model->id]))
            ->assertRedirect(route('login'));

        $this->post($this->url('admin.models.import'), [])
            ->assertRedirect(route('login'));
    }

    public function test_export_downloads_the_models_schema()
    {
        $model = $this->create('articles', 'Articles');

        $response = $this->actingAs(User::factory()->create())
            ->get($this->url('admin.models.export', ['model' => $model->id]))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="articles.json"');

        $this->assertSame($this->manager()->export($model), $response->json());
    }

    public function test_exporting_a_model_being_deleted_redirects_with_a_toast()
    {
        $model = $this->create('articles', 'Articles');
        $this->manager()->deleteModel($model);

        $this->actingAs(User::factory()->create())
            ->get($this->url('admin.models.export', ['model' => $model->id]))
            ->assertRedirect($this->url('admin.models.index'))
            ->assertInertiaFlash('toast.type', 'error');
    }

    public function test_another_sites_model_cannot_be_exported()
    {
        $model = $this->create('articles', 'Articles');
        $other = $this->makeSite(Str::lower(Str::random(12)).'.test');

        $this->actingAs(User::factory()->create())
            ->get($this->url('admin.models.export', ['model' => $model->id], $other))
            ->assertNotFound();
    }

    public function test_import_creates_a_model_from_the_files_own_slug_and_label()
    {
        $file = $this->schemaFile('articles', 'Articles');

        $response = $this->actingAs(User::factory()->create())
            ->post($this->url('admin.models.import'), ['file' => $file]);

        $model = SchemaModel::where('slug', 'articles')->sole();
        $this->assertSame('Articles', $model->label);
        $this->assertSame(['title'], $model->fields()->pluck('key')->all());

        $response->assertRedirect($this->url('admin.models.builder', ['model' => $model->id]));
    }

    public function test_import_can_override_the_slug_and_label()
    {
        $file = $this->schemaFile('articles', 'Articles');

        $this->actingAs(User::factory()->create())
            ->post($this->url('admin.models.import'), [
                'file' => $file,
                'slug' => 'articles_copy',
                'label' => 'Articles Copy',
            ]);

        $this->assertSame(0, SchemaModel::where('slug', 'articles')->count());

        $copy = SchemaModel::where('slug', 'articles_copy')->sole();
        $this->assertSame('Articles Copy', $copy->label);
    }

    public function test_malformed_json_is_rejected_as_a_file_error()
    {
        $file = UploadedFile::fake()->createWithContent('schema.json', 'not json');

        $this->actingAs(User::factory()->create())
            ->post($this->url('admin.models.import'), ['file' => $file])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, SchemaModel::query()->count());
    }

    public function test_a_pasted_answer_is_imported_like_a_file()
    {
        $json = (string) json_encode((new ModelSchema('articles', 'Articles', fields: [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
        ]))->toJson());
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post($this->url('admin.models.import'), ['text' => $json])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->post($this->url('admin.models.import'), ['text' => "Here it is.\n\n```json\n{$json}\n```\n\nTell me {if} you want more.", 'slug' => 'news'])
            ->assertSessionHasNoErrors();

        foreach (['articles', 'news'] as $slug) {
            $model = SchemaModel::where('slug', $slug)->sole();
            $this->assertSame(['title'], $model->fields()->pluck('key')->all());
        }
    }

    public function test_a_broken_or_missing_answer_is_refused()
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post($this->url('admin.models.import'), [])
            ->assertSessionHasErrors(['file' => 'Choose a file or paste the answer.', 'text' => 'Choose a file or paste the answer.']);

        $this->actingAs($admin)
            ->post($this->url('admin.models.import'), ['text' => 'Sure! {"version": 1,'])
            ->assertSessionHasErrors('text');

        $this->actingAs($admin)
            ->post($this->url('admin.models.import'), ['text' => '{"version":1,"model":{"slug":"a","label":"A"},"fields":[{"key":"x","label":"X","type":"nonsense"}]}'])
            ->assertSessionHasErrors('text');

        $this->assertSame(0, SchemaModel::query()->count());
    }

    public function test_the_instructions_are_only_for_those_who_may_import()
    {
        $this->actingAs($this->member([Ability::MODELS_VIEW]))
            ->get($this->url('admin.models.index'))
            ->assertInertia(fn ($page) => $page->where('assistantText', null));

        $this->actingAs($this->member([Ability::MODELS_VIEW]))
            ->post($this->url('admin.models.import'), ['text' => '{}'])
            ->assertForbidden();

        $this->actingAs($this->member([Ability::MODELS_VIEW, Ability::MODELS_IMPORT]))
            ->get($this->url('admin.models.index'))
            ->assertInertia(fn ($page) => $page->where('assistantText', fn (string $text) => str_contains($text, 'What I want to keep')));
    }

    public function test_a_slug_already_in_use_in_the_file_is_rejected_as_a_slug_error()
    {
        $this->create('articles', 'Articles');
        $file = $this->schemaFile('articles', 'Another Articles');

        $this->actingAs(User::factory()->create())
            ->post($this->url('admin.models.import'), ['file' => $file])
            ->assertSessionHasErrors('slug');

        $this->assertSame(1, SchemaModel::query()->count());
    }

    public function test_an_overriding_slug_already_in_use_is_rejected_as_a_slug_error()
    {
        $this->create('articles', 'Articles');
        $file = $this->schemaFile('other', 'Other');

        $this->actingAs(User::factory()->create())
            ->post($this->url('admin.models.import'), ['file' => $file, 'slug' => 'articles'])
            ->assertSessionHasErrors('slug');

        $this->assertSame(1, SchemaModel::query()->count());
    }

    public function test_guests_cannot_duplicate_a_model()
    {
        $model = $this->create('articles', 'Articles');

        $this->post($this->url('admin.models.duplicate', ['model' => $model->id]), [
            'slug' => 'articles_copy',
            'label' => 'Articles Copy',
        ])->assertRedirect(route('login'));
    }

    public function test_duplicating_a_model_copies_its_fields_with_new_ids()
    {
        $model = $this->create('articles', 'Articles');

        $response = $this->actingAs(User::factory()->create())
            ->post($this->url('admin.models.duplicate', ['model' => $model->id]), [
                'slug' => 'articles_copy',
                'label' => 'Articles Copy',
            ]);

        $copy = SchemaModel::where('slug', 'articles_copy')->sole();
        $this->assertSame('Articles Copy', $copy->label);
        $this->assertSame(['title', 'body'], $copy->fields()->pluck('key')->all());
        $this->assertNotSame($model->fields()->pluck('id')->all(), $copy->fields()->pluck('id')->all());

        // The source is unaffected.
        $this->assertSame(['title', 'body'], $model->fields()->pluck('key')->all());

        $response->assertRedirect($this->url('admin.models.builder', ['model' => $copy->id]));
    }

    public function test_duplicating_a_model_being_deleted_shows_an_error_toast()
    {
        $model = $this->create('articles', 'Articles');
        $this->manager()->deleteModel($model);

        $this->actingAs(User::factory()->create())
            ->post($this->url('admin.models.duplicate', ['model' => $model->id]), [
                'slug' => 'articles_copy',
                'label' => 'Articles Copy',
            ])
            ->assertRedirect($this->url('admin.models.index'))
            ->assertInertiaFlash('toast.type', 'error');
    }

    public function test_duplicating_with_a_taken_slug_is_rejected()
    {
        $model = $this->create('articles', 'Articles');
        $this->create('pages', 'Pages');

        $this->actingAs(User::factory()->create())
            ->post($this->url('admin.models.duplicate', ['model' => $model->id]), [
                'slug' => 'pages',
                'label' => 'Another Pages',
            ])
            ->assertSessionHasErrors('slug');
    }

    public function test_another_sites_model_cannot_be_duplicated()
    {
        $model = $this->create('articles', 'Articles');
        $other = $this->makeSite(Str::lower(Str::random(12)).'.test');

        $this->actingAs(User::factory()->create())
            ->post($this->url('admin.models.duplicate', ['model' => $model->id], $other), [
                'slug' => 'articles_copy',
                'label' => 'Articles Copy',
            ])
            ->assertNotFound();
    }

    public function test_an_import_cannot_link_to_a_model_the_importer_cannot_view()
    {
        $authors = $this->create('authors', 'Authors');

        // May import models, but holds nothing on Authors. The file names
        // Authors by number only, so the refusal doesn't name it.
        $this->actingAs($this->member([Ability::MODELS_IMPORT]))
            ->post($this->url('admin.models.import'), ['file' => $this->linkingFile($authors)])
            ->assertSessionHasErrors(['file' => '"Author" links to a model that this file names only by a number, and no model you can view matches it. Export the file again, or choose to leave such links out.']);
        $this->assertFalse(SchemaModel::where('slug', 'posts')->exists());

        // Someone who can see Authors' entries as well may link to them.
        $this->actingAs($this->member([Ability::MODELS_IMPORT], ['authors' => [Ability::ENTRIES_VIEW]]))
            ->post($this->url('admin.models.import'), ['file' => $this->linkingFile($authors)])
            ->assertSessionHasNoErrors();
        $this->assertTrue(SchemaModel::where('slug', 'posts')->exists());
    }

    public function test_a_copy_cannot_link_to_a_model_the_copier_cannot_view()
    {
        $authors = $this->create('authors', 'Authors');
        $posts = $this->manager()->createModel(new ModelSchema('posts', 'Posts', fields: [
            new FieldSpec((string) Str::uuid(), 'author', 'Author', 'relation', $this->linkTo($authors)),
        ]))->model;
        $this->assertNotNull($posts);
        $message = '"Author": your role can\'t view Authors entries, so it can\'t link to them.';

        // A copy needs what an export needs.
        $this->actingAs($this->member([Ability::MODELS_CREATE]))
            ->post($this->url('admin.models.duplicate', ['model' => $posts->id]), ['slug' => 'posts_copy', 'label' => 'Posts Copy'])
            ->assertForbidden();

        $this->actingAs($this->member([Ability::MODELS_CREATE, Ability::MODELS_EXPORT]))
            ->post($this->url('admin.models.duplicate', ['model' => $posts->id]), ['slug' => 'posts_copy', 'label' => 'Posts Copy'])
            ->assertSessionHasErrors(['slug' => $message]);
        $this->assertFalse(SchemaModel::where('slug', 'posts_copy')->exists());

        $this->actingAs($this->member([Ability::MODELS_CREATE, Ability::MODELS_EXPORT], ['authors' => [Ability::ENTRIES_VIEW]]))
            ->post($this->url('admin.models.duplicate', ['model' => $posts->id]), ['slug' => 'posts_copy', 'label' => 'Posts Copy'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(SchemaModel::where('slug', 'posts_copy')->exists());
    }

    public function test_links_survive_a_move_to_another_site()
    {
        // Belongs to both sites.
        $admin = User::factory()->create(['is_install_owner' => true]);
        $authors = $this->create('authors', 'Authors');
        $posts = $this->manager()->createModel(new ModelSchema('posts', 'Posts', fields: [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'author', 'Author', 'relation', $this->linkTo($authors)),
        ]))->model;
        $this->assertNotNull($posts);
        // Posts also links to itself.
        $this->manager()->save($posts, ModelSchema::fromModel($posts)->withFields([
            ...ModelSchema::fromModel($posts)->fields,
            new FieldSpec((string) Str::uuid(), 'parent', 'Parent', 'relation', $this->linkTo($posts)),
        ]));
        // Authors links back, so neither model can be first with every link.
        $this->manager()->save($authors, ModelSchema::fromModel($authors)->withFields([
            ...ModelSchema::fromModel($authors)->fields,
            new FieldSpec((string) Str::uuid(), 'best', 'Best post', 'relation', $this->linkTo($posts)),
        ]));

        $files = [];
        foreach (['authors' => $authors, 'posts' => $posts] as $slug => $model) {
            $files[$slug] = (string) $this->actingAs($admin)
                ->get($this->url('admin.models.export', ['model' => $model->id]))
                ->assertOk()
                ->getContent();
        }

        $written = json_decode($files['posts'], true)['fields'][1]['settings']['target'];
        $this->assertSame(['authors', 'title'], [$written['model_slug'], $written['label_key']]);

        $other = $this->makeSite(Str::lower(Str::random(12)).'.test');
        $import = fn (string $slug, array $more = []) => $this->actingAs($admin)->post($this->url('admin.models.import', [], $other), [
            'file' => UploadedFile::fake()->createWithContent('schema.json', $files[$slug]),
            ...$more,
        ]);

        $import('posts')->assertSessionHasErrors(['file' => '"Author" links to the model "authors", which isn\'t here or which your role can\'t view. Import that model first, or choose to leave such links out.']);

        $import('posts', ['leave_out_links' => '1'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.type', 'warning');
        $import('authors')->assertSessionHasNoErrors();

        [$newPosts, $newAuthors] = array_map(
            fn (string $slug) => SchemaModel::withoutGlobalScopes()->where('tenant_id', $other->id)->where('slug', $slug)->sole(),
            ['posts', 'authors'],
        );
        $fields = fn (SchemaModel $model) => SchemaField::withoutGlobalScopes()->where('model_id', $model->id)->get()->keyBy('key');

        $this->assertEqualsCanonicalizing(['title', 'parent'], $fields($newPosts)->keys()->all());
        $this->assertEquals(
            ['model' => $newPosts->id, 'label_field' => $fields($newPosts)['title']->id],
            $fields($newPosts)['parent']->settings['target'],
        );
        $this->assertEquals(
            ['model' => $newPosts->id, 'label_field' => $fields($newPosts)['title']->id],
            $fields($newAuthors)['best']->settings['target'],
        );
    }

    public function test_an_import_says_the_same_for_a_model_it_hides_as_for_a_missing_one()
    {
        $this->create('authors', 'Authors');
        $json = fn (string $slug) => (string) json_encode((new ModelSchema('posts', 'Posts', fields: [
            new FieldSpec((string) Str::uuid(), 'author', 'Author', 'relation', [
                'target' => ['model' => 1, 'label_field' => (string) Str::uuid(), 'model_slug' => $slug, 'label_key' => 'title'],
            ]),
        ]))->toJson());
        $importer = $this->member([Ability::MODELS_IMPORT]);

        foreach (['authors', 'nothing'] as $slug) {
            $this->actingAs($importer)
                ->post($this->url('admin.models.import'), ['text' => $json($slug)])
                ->assertSessionHasErrors(['text' => "\"Author\" links to the model \"{$slug}\", which isn't here or which your role can't view. Import that model first, or choose to leave such links out."]);
        }

        $this->assertFalse(SchemaModel::where('slug', 'posts')->exists());
    }

    public function test_an_earlier_file_of_a_model_that_links_to_itself_imports()
    {
        $title = (string) Str::uuid();
        $json = (string) json_encode((new ModelSchema('pages', 'Pages', fields: [
            new FieldSpec($title, 'title', 'Title', 'text'),
            // The id is the one the model had where the file was written.
            new FieldSpec((string) Str::uuid(), 'parent', 'Parent', 'relation', ['target' => ['model' => 987, 'label_field' => $title]]),
        ]))->toJson());

        $this->actingAs($this->member([Ability::MODELS_IMPORT]))
            ->post($this->url('admin.models.import'), ['text' => $json])
            ->assertSessionHasNoErrors();

        $pages = SchemaModel::where('slug', 'pages')->sole();
        $fields = $pages->fields()->get()->keyBy('key');
        $this->assertEquals(['model' => $pages->id, 'label_field' => $fields['title']->id], $fields['parent']->settings['target']);
    }

    /**
     * A file for a Posts model with a relation to $target.
     */
    private function linkingFile(SchemaModel $target): UploadedFile
    {
        $schema = (new ModelSchema('posts', 'Posts', fields: [
            new FieldSpec((string) Str::uuid(), 'author', 'Author', 'relation', $this->linkTo($target)),
        ]))->toJson();

        return UploadedFile::fake()->createWithContent('schema.json', (string) json_encode($schema));
    }

    /**
     * The settings of a relation to $target, naming its entries by its title.
     *
     * @return array<string, mixed>
     */
    private function linkTo(SchemaModel $target): array
    {
        return ['target' => ['model' => $target->id, 'label_field' => (string) $target->fields()->where('key', 'title')->value('id')], 'multiple' => false];
    }

    /**
     * A member whose role holds $global for every model and $scoped for the
     * models named by slug.
     *
     * @param  list<string>  $global
     * @param  array<string, list<string>>  $scoped
     */
    private function member(array $global, array $scoped = []): User
    {
        static $n = 0;
        $role = Role::create(['tenant_id' => $this->site->id, 'name' => 'Custom '.++$n]);
        $role->syncAbilities($global);
        $role->syncModelAbilities(collect($scoped)->mapWithKeys(fn (array $abilities, string $slug) => [
            SchemaModel::query()->where('slug', $slug)->value('id') => $abilities,
        ])->all());

        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    private function schemaFile(string $slug, string $label): UploadedFile
    {
        $schema = (new ModelSchema($slug, $label, fields: [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
        ]))->toJson();

        return UploadedFile::fake()->createWithContent('schema.json', (string) json_encode($schema));
    }
}
