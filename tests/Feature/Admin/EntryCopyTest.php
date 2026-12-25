<?php

namespace Tests\Feature\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Files\FileStore;
use App\Models\Role;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use StarDust\Read\Entry;
use Tests\Concerns\CrossSite;
use Tests\Concerns\FakeUploads;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * One long scenario for the copy itself, because a StarDust test costs a
 * set-up and a drain however small.
 */
class EntryCopyTest extends TestCase
{
    use CrossSite, FakeUploads, ManagesTestModels, RefreshDatabase, UsesStarDust;

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
        Storage::fake('files');
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_a_copy_starts_with_the_originals_values_and_saves_as_a_new_entry()
    {
        $editor = User::factory()->create();
        $authors = $this->create('authors', 'Authors');
        $author = app(EntryManager::class)->create($authors, ['title' => 'Ada']);
        [$titleId, $publishedId] = [(string) Str::uuid(), (string) Str::uuid()];
        $result = $this->manager()->createModel(new ModelSchema('pages', 'Pages', fields: [
            new FieldSpec($titleId, 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'address', 'Address', 'text', ['fill_from' => $titleId], required: true),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'blocks'),
            new FieldSpec((string) Str::uuid(), 'photo', 'Photo', 'file'),
            new FieldSpec((string) Str::uuid(), 'writer', 'Writer', 'relation', ['target' => ['model' => $authors->id, 'label_field' => $authors->fields->firstWhere('key', 'title')->id]]),
            new FieldSpec((string) Str::uuid(), 'note', 'Note', 'text'),
            new FieldSpec($publishedId, 'published', 'Published', 'checkbox', filterable: true),
        ]));
        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());
        $pages = $result->model;
        $this->drain();
        app(PublicAccess::class)->put(new PublicModel($pages->id, $publishedId));

        $photo = app(FileStore::class)->store($this->png());
        $blocks = [
            ['id' => 'pict0001', 'type' => 'picture', 'data' => ['picture' => $photo->uuid, 'caption' => 'The oven', 'old_note' => 'From before']],
            ['id' => 'gone0001', 'type' => 'shop.product', 'data' => ['sku' => 'A1', 'note' => 'Sold out ']],
        ];
        $id = app(EntryManager::class)->create($pages, [
            'title' => 'Home', 'address' => 'home', 'body' => $blocks, 'photo' => $photo->uuid,
            'writer' => $author, 'note' => 'Kept by its module', 'published' => 1,
        ], $editor->id);

        // Since the entry was written, its file went to the trash, the entry
        // it links to was deleted and the module of one field was turned off.
        app(FileStore::class)->delete($photo);
        app(EntryManager::class)->trash($authors, app(EntryManager::class)->get($authors, $author));
        app(EntryManager::class)->delete($authors, app(EntryManager::class)->get($authors, $author));
        SchemaField::query()->where('model_id', $pages->id)->where('key', 'note')->update(['type' => 'shop.note']);
        $pages->load('fields');

        $page = $this->actingAs($editor)
            ->get($this->url('admin.models.entries.create', ['model' => $pages->id, 'copy' => $id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/entries/Create')
                ->where('copy.of', $id)
                ->where('copy.name', 'Home')
                ->where('copy.values.title', 'Home (copy)')
                ->where('copy.values.address', null)
                ->where('copy.values.published', false)
                ->where('copy.values.photo', $photo->uuid)
                ->where('copy.values.writer', $author)
                ->where('copy.publicAtOnce', false)
                ->where('copy.links.writer.'.$author.'.state', 'missing'));
        // Opening the form stores nothing.
        $this->assertCount(1, app(EntryManager::class)->page($pages)->rows);

        // What the form sends back, with the new ids its blocks were given.
        $values = $page->inertiaProps('copy.values');
        $values['body'] = [[...$values['body'][0], 'id' => 'newp0001'], [...$values['body'][1], 'id' => 'newg0001']];
        unset($values['note']);

        $this->post($this->url('admin.models.entries.store', ['model' => $pages->id]), [
            'fields' => $values,
            'copy_of' => $id,
            'block_ids' => ['body' => ['newp0001' => 'pict0001', 'newg0001' => 'gone0001']],
        ])->assertSessionHasNoErrors();

        [$copy, $original] = app(EntryManager::class)->page($pages)->rows;
        $this->assertSame($id, $original->id);
        $this->assertSame('Home (copy)', $copy->fields['title']);
        $this->assertSame('home-copy', $copy->fields['address']);
        $this->assertSame(0, (int) $copy->fields['published']);
        $this->assertSame($photo->uuid, $copy->fields['photo']);
        $this->assertSame($author, (int) $copy->fields['writer']);
        $this->assertSame('Kept by its module', $copy->fields['note']);
        $this->assertSame(['newp0001', 'newg0001'], array_column($copy->fields['body'], 'id'));
        $this->assertSame('From before', $copy->fields['body'][0]['data']['old_note']);
        // Exactly as it was, with the space the form cuts off.
        $this->assertSame('Sold out ', $copy->fields['body'][1]['data']['note']);
        $this->assertSame(['pict0001', 'gone0001'], array_column($original->fields['body'], 'id'));
        $this->assertSame('Home', $original->fields['title']);

        // Without the original, the same values are refused like any new ones.
        $store = $this->url('admin.models.entries.store', ['model' => $pages->id]);
        $this->post($store, ['fields' => [...$values, 'title' => 'Other']])->assertSessionHasErrors('fields.body.1');
        $this->post($store, ['fields' => [...$values, 'title' => 'Other', 'body' => []]])->assertSessionHasErrors(['fields.photo', 'fields.writer']);

        $this->refusesWhatMayNotBeCopied($editor, $pages, $authors, $original);
    }

    private function refusesWhatMayNotBeCopied(User $editor, SchemaModel $pages, SchemaModel $authors, Entry $original): void
    {
        $form = fn (SchemaModel $model, int|string $id) => $this->url('admin.models.entries.create', ['model' => $model->id, 'copy' => $id]);
        $store = $this->url('admin.models.entries.store', ['model' => $pages->id]);
        $elsewhere = app(EntryManager::class)->create($authors, ['title' => 'Grace']);

        // The errors of the save before this would count as a form coming back.
        $this->flushSession();
        $this->actingAs($editor)->get($form($pages, $elsewhere))->assertNotFound();
        // An id that names no entry of this model is saved as any new one.
        $this->post($store, ['fields' => ['title' => 'Fresh'], 'copy_of' => $elsewhere])->assertSessionHasNoErrors()->assertRedirect();
        $this->get($form($pages, 'abc'))->assertNotFound();
        $this->post($store, ['fields' => ['title' => 'No'], 'copy_of' => 'abc'])->assertNotFound();

        foreach ([Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE] as $only) {
            $this->actingAs($this->memberWith([$only]))->get($form($pages, $original->id))->assertForbidden();
        }

        $this->actingAs($this->memberWith([Ability::ENTRIES_CREATE]))
            ->post($store, ['fields' => ['title' => 'No'], 'copy_of' => $original->id])
            ->assertForbidden();

        app(EntryManager::class)->trash($pages, $original);
        $this->actingAs($editor)->get($form($pages, $original->id))->assertNotFound();
        $this->post($store, ['fields' => ['title' => 'No'], 'copy_of' => $original->id])
            ->assertSessionHasErrors('form');
        $this->assertCount(2, app(EntryManager::class)->page($pages)->rows);

        // Deleted for good while its copy is being written. A refused save
        // comes back to the same address, which has to keep the form up.
        app(EntryManager::class)->delete($pages, app(EntryManager::class)->get($pages, $original->id));
        $this->flushSession();
        $this->actingAs($editor)->get($form($pages, $original->id))->assertNotFound();
        $this->followingRedirects()->from($form($pages, $original->id))
            ->post($store, ['fields' => ['title' => ''], 'copy_of' => $original->id])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/entries/Create')->where('copy', null));
        $this->post($store, ['fields' => ['title' => 'Kept'], 'copy_of' => $original->id])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['Kept', 'Fresh', 'Home (copy)'], array_map(fn (Entry $entry) => $entry->fields['title'], app(EntryManager::class)->page($pages)->rows));

        // Last, since a request to another site leaves that one current.
        $other = $this->makeSite(Str::lower(Str::random(12)).'.test');
        $this->actingAs($editor)
            ->get($this->url('admin.models.entries.create', ['model' => $pages->id, 'copy' => $original->id], $other))
            ->assertNotFound();
    }

    /**
     * @param  list<string>  $abilities
     */
    private function memberWith(array $abilities): User
    {
        $role = Role::create(['tenant_id' => $this->site->id, 'name' => 'Only '.Str::random(8)]);
        $role->syncAbilities($abilities);

        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }
}
