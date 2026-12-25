<?php

namespace Tests\Feature\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Api\ApiKeys;
use App\Entries\EntryCheck;
use App\Entries\EntryChecks;
use App\Entries\EntryManager;
use App\Entries\EntryToCheck;
use App\Entries\VersionLimits;
use App\Models\Activity;
use App\Models\EntryVersion;
use App\Models\Role;
use App\Models\SchemaChange;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\Operations\RenameField;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use App\StarDust\StarDustService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Concerns\CrossSite;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * Whole scenarios, because a StarDust test costs set-up however small.
 * Requests go through the test site's own domain, as in EntryControllerTest.
 */
class EntryVersionControllerTest extends TestCase
{
    use CrossSite, ManagesTestModels, RefreshDatabase, UsesStarDust;

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_the_history_lists_compares_and_restores_versions()
    {
        $model = $this->create('articles', 'Articles');
        $entries = app(EntryManager::class);
        $rina = $this->memberWith([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE]);
        $sam = $this->memberWith([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE_OWN]);

        $id = $entries->create($model, ['title' => 'One', 'body' => 'First'], $rina->id);
        $entries->update($model, $id, ['title' => 'Two', 'body' => 'First'], keyId: 5);
        $entries->update($model, $id, ['title' => 'Two', 'body' => 'Second'], 999_999);

        $this->actingAs($rina)->getJson($this->versionUrl('index', $model, $id))
            ->assertOk()
            ->assertJsonPath('data.*.version', [3, 2, 1])
            ->assertJsonPath('data.*.latest', [true, false, false])
            ->assertJsonPath('data.*.saved_by.kind', ['former', 'key', 'person'])
            ->assertJsonPath('data.2.saved_by.name', $rina->name)
            ->assertJsonPath('data.*.changed', [['Body'], ['Title'], []])
            ->assertJsonPath('next', null)
            ->assertJsonPath('limits', ['days' => 90, 'count' => 100]);

        $this->getJson($this->versionUrl('index', $model, $id, ['before' => 2]))->assertJsonPath('data.*.version', [1]);

        $this->getJson($this->versionUrl('show', $model, $id, ['version' => 2]))
            ->assertOk()
            ->assertJsonPath('values.title', 'Two')
            ->assertJsonPath('values.body', 'First')
            ->assertJsonPath('before.title', 'One')
            ->assertJsonPath('before.body', 'First')
            ->assertJsonPath('now.title', 'Two')
            ->assertJsonPath('now.body', 'Second')
            ->assertJsonPath('may_restore', true);
        $this->getJson($this->versionUrl('show', $model, $id, ['version' => 3]))
            ->assertJsonPath('values.body', 'Second')
            ->assertJsonPath('may_restore', false);
        $this->getJson($this->versionUrl('show', $model, $id, ['version' => 9]))->assertNotFound();

        // Sam may look at Rina's entry and change only his own.
        $this->actingAs($sam)->getJson($this->versionUrl('show', $model, $id, ['version' => 1]))->assertOk()->assertJsonPath('may_restore', false);
        $this->post($this->versionUrl('restore', $model, $id, ['version' => 1]), ['current' => 3])->assertForbidden();

        // A restore made from an older look at the entry changes nothing.
        $this->actingAs($rina)->post($this->versionUrl('restore', $model, $id, ['version' => 1]), ['current' => 2])->assertRedirect();
        $this->assertSame(3, $entries->version($entries->get($model, $id)));

        // Since then the title may be at most two characters, so the old one no
        // longer fits, and the body has been replaced by another field.
        $title = $model->fields->firstWhere('key', 'title');
        $title->update(['settings' => ['max_length' => 2]]);
        SchemaField::query()->where('key', 'body')->update(['id' => (string) Str::uuid()]);

        $this->getJson($this->versionUrl('show', $model, $id, ['version' => 1]))
            ->assertJsonPath('kept.body', 'added')
            ->assertJsonPath('kept.title', 'refused')
            ->assertJsonPath('removed.0.label', 'Body')
            ->assertJsonPath('removed.0.value', 'First');

        $title->update(['settings' => null]);

        $this->post($this->versionUrl('restore', $model, $id, ['version' => 1]), ['current' => 3])
            ->assertRedirect($this->url('admin.models.entries.edit', ['model' => $model->id, 'entry' => $id]));

        $now = $entries->get($model, $id);
        $this->assertSame(['One', 'Second', 4], [$now->fields['title'], $now->fields['body'], $entries->version($now)]);
        $this->assertSame($rina->id, $entries->updatedBy($now));
        $this->assertSame(3, EntryVersion::query()->count());

        // Neither the trash nor another site has a history to open.
        $other = $this->makeSite(Str::lower(Str::random(12)).'.test');
        $this->getJson($this->url('admin.models.entries.versions.index', ['model' => $model->id, 'entry' => $id], $other))->assertNotFound();
        $this->asSite($this->site);
        $entries->trash($model, $now);
        $this->getJson($this->versionUrl('index', $model, $id))->assertNotFound();
    }

    public function test_going_back_on_a_published_entry_takes_the_right_to_publish()
    {
        $box = (string) Str::uuid();
        $result = $this->manager()->createModel(new ModelSchema('posts', 'Posts', fields: [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec($box, 'live', 'Live', 'checkbox', filterable: true),
        ]));
        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());
        $model = $result->model;
        $this->site->update(['settings' => ['public_access' => ['models' => [['model_id' => $model->id, 'published_field' => $box]]]]]);

        $entries = app(EntryManager::class);
        $writer = $this->memberWith([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE]);
        $publisher = $this->memberWith([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE, Ability::ENTRIES_PUBLISH]);

        $live = $entries->create($model, ['title' => 'Old', 'live' => 0]);
        $entries->update($model, $live, ['title' => 'New', 'live' => 1]);
        $first = ['version' => 1];

        $this->actingAs($writer)->getJson($this->versionUrl('show', $model, $live, $first))
            ->assertJsonPath('may_restore', false)
            ->assertJsonPath('refused', fn (?string $why) => str_contains((string) $why, 'published'));
        $this->post($this->versionUrl('restore', $model, $live, $first), ['current' => 2])->assertInertiaFlash('toast.type', 'error');
        $this->assertSame(['New', 2], [$entries->get($model, $live)->fields['title'], $entries->version($entries->get($model, $live))]);

        $this->actingAs($publisher)->getJson($this->versionUrl('show', $model, $live, $first))
            ->assertJsonPath('may_restore', true)
            ->assertJsonPath('refused', null);
        $this->post($this->versionUrl('restore', $model, $live, $first), ['current' => 2])->assertInertiaFlash('toast.type', 'success');

        // The old text is back and the entry stays online.
        $now = $entries->get($model, $live);
        $this->assertSame(['Old', 1], [$now->fields['title'], (int) $now->fields['live']]);

        // A draft takes only the right to edit.
        $draft = $entries->create($model, ['title' => 'Old', 'live' => 0]);
        $entries->update($model, $draft, ['title' => 'New', 'live' => 0]);
        $this->actingAs($writer)->post($this->versionUrl('restore', $model, $draft, $first), ['current' => 2])->assertInertiaFlash('toast.type', 'success');
        $this->assertSame('Old', $entries->get($model, $draft)->fields['title']);
    }

    public function test_a_version_saved_by_an_api_key_carries_the_name_of_the_key()
    {
        $model = $this->create('articles', 'Articles');
        $entries = app(EntryManager::class);
        $rina = $this->memberWith([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE]);
        ['key' => $key] = app(ApiKeys::class)->create($rina, 'Newsletter', [], []);

        $id = $entries->create($model, ['title' => 'One'], $rina->id);
        $entries->update($model, $id, ['title' => 'Two'], $key->user_id, keyId: $key->id);
        $entries->update($model, $id, ['title' => 'Three'], $rina->id);

        $this->actingAs($rina)->getJson($this->versionUrl('index', $model, $id))
            ->assertJsonPath('data.1.saved_by', ['kind' => 'key', 'name' => 'Newsletter']);
    }

    public function test_whoever_may_delete_an_entry_may_delete_its_history()
    {
        $model = $this->create('articles', 'Articles');
        $entries = app(EntryManager::class);
        $editor = $this->memberWith([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE]);
        $remover = $this->memberWith([Ability::ENTRIES_VIEW, Ability::ENTRIES_DELETE]);

        $id = $entries->create($model, ['title' => 'Call', 'body' => '0812 0000'], $editor->id);
        $entries->update($model, $id, ['title' => 'Call', 'body' => 'Write to us'], $editor->id);
        $other = $entries->create($model, ['title' => 'Other'], $editor->id);
        $entries->update($model, $other, ['title' => 'Another'], $editor->id);

        $this->actingAs($editor)->getJson($this->versionUrl('index', $model, $id))->assertJsonPath('deletable', 0);
        $this->actingAs($editor)->delete($this->versionUrl('destroy', $model, $id))->assertForbidden();

        $this->actingAs($remover)->getJson($this->versionUrl('index', $model, $id))->assertJsonPath('deletable', 1);
        $this->actingAs($remover)->delete($this->versionUrl('destroy', $model, $id))->assertRedirect();

        $this->assertSame([$other], EntryVersion::query()->pluck('entry_id')->all());
        $this->assertSame('Write to us', $entries->get($model, $id)->fields['body']);
        $row = Activity::query()->where('action', 'entry.history_deleted')->sole();
        $this->assertSame(['entry' => $id, 'versions' => 1], $row->properties);
    }

    public function test_only_whoever_may_manage_history_sets_how_long_it_is_kept()
    {
        $url = $this->url('admin.entry-history.update');

        $this->actingAs($this->memberWith([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE]))
            ->put($url, ['days' => 30, 'count' => 20])
            ->assertForbidden();

        $this->actingAs($this->memberWith([Ability::HISTORY_UPDATE]))
            ->put($url, ['days' => -1, 'count' => 0])
            ->assertSessionHasErrors(['days', 'count']);
        $this->put($url, ['days' => 30, 'count' => 20])->assertSessionHasNoErrors();

        $this->site->refresh();
        $this->asSite($this->site);
        $this->assertSame([30, 20], [app(VersionLimits::class)->days(), app(VersionLimits::class)->count()]);
        $this->assertEquals(['days' => 30, 'count' => 20], Activity::query()->sole()->properties);
    }

    public function test_a_restore_waits_for_a_rename_that_was_only_half_recorded()
    {
        $model = $this->create('articles', 'Articles');
        $entries = app(EntryManager::class);
        $rina = $this->memberWith([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE]);
        $id = $entries->create($model, ['title' => 'One', 'body' => 'World']);
        $entries->update($model, $id, ['title' => 'Two', 'body' => 'World']);
        $this->drain();

        $body = $model->fields()->where('key', 'body')->firstOrFail();
        $batch = (string) Str::uuid();
        $rename = new RenameField($body->id, $body->stardust_field_id, 'Body', 'body', 'text');
        SchemaChange::create(['batch' => $batch, 'model_id' => $model->id, 'op' => 'rename', 'field_id' => $body->id, 'payload' => $rename->payload(), 'status' => SchemaChange::FAILED]);
        app(StarDustService::class)->renameField($model->stardust_model_id, $body->stardust_field_id, 'text');
        $this->drain();

        $this->actingAs($rina)->post($this->versionUrl('restore', $model, $id, ['version' => 1]), ['current' => 2])
            ->assertInertiaFlash('toast.type', 'error');
        $now = $entries->get($model, $id);
        $this->assertSame(['Two', 'World'], [$now->fields['title'], $now->fields['text']]);

        $this->assertSame(SaveResult::DONE, app(SchemaManager::class)->retry($batch)->status);

        $this->post($this->versionUrl('restore', $model, $id, ['version' => 1]), ['current' => 2])
            ->assertInertiaFlash('toast.type', 'success');
        $now = $entries->get($model->fresh(), $id);
        $this->assertSame(['One', 'World'], [$now->fields['title'], $now->fields['text']]);
    }

    public function test_a_restore_takes_its_turn_with_the_other_saves_of_a_model()
    {
        $model = $this->create('articles', 'Articles');
        app(EntryChecks::class)->add('nothing', new class implements EntryCheck
        {
            public function problems(EntryToCheck $entry): array
            {
                return [];
            }
        });
        $entries = app(EntryManager::class);
        $rina = $this->memberWith([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE]);
        $id = $entries->create($model, ['title' => 'One']);
        $entries->update($model, $id, ['title' => 'Two']);
        $lock = Cache::lock("entry-checks:{$model->id}", 60);
        $this->assertTrue($lock->get());
        Sleep::fake(syncWithCarbon: true);
        $restore = fn () => $this->actingAs($rina)->post($this->versionUrl('restore', $model, $id, ['version' => 1]), ['current' => 2]);

        $restore()->assertInertiaFlash('toast.type', 'error');
        $this->assertSame('Two', $entries->get($model, $id)->fields['title']);

        $lock->release();

        $restore()->assertInertiaFlash('toast.type', 'success');
        $this->assertSame('One', $entries->get($model, $id)->fields['title']);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function versionUrl(string $action, SchemaModel $model, int $entryId, array $parameters = []): string
    {
        return $this->url("admin.models.entries.versions.{$action}", ['model' => $model->id, 'entry' => $entryId, ...$parameters]);
    }

    /**
     * @param  list<string>  $abilities
     */
    private function memberWith(array $abilities): User
    {
        static $n = 0;
        $role = Role::create(['tenant_id' => $this->site->id, 'name' => 'Custom '.++$n]);
        $role->syncAbilities($abilities);

        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }
}
