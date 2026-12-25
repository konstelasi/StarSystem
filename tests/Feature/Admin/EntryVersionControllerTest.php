<?php

namespace Tests\Feature\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Entries\VersionLimits;
use App\Models\Activity;
use App\Models\EntryVersion;
use App\Models\Role;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_a_published_entry_goes_back_only_for_whoever_may_publish()
    {
        $model = $this->create('articles', 'Articles');
        $entries = app(EntryManager::class);
        $id = $entries->create($model, ['title' => 'One', 'body' => 'First']);
        $entries->update($model, $id, ['title' => 'Two', 'body' => 'First']);
        app(PublicAccess::class)->put(new PublicModel($model->id, null));

        $this->actingAs($this->memberWith([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE]));
        $this->getJson($this->versionUrl('show', $model, $id, ['version' => 1]))->assertOk()->assertJsonPath('may_restore', false);
        $this->post($this->versionUrl('restore', $model, $id, ['version' => 1]), ['current' => 2])->assertInertiaFlash('toast.type', 'error');
        $this->assertSame('Two', $entries->get($model, $id)?->fields['title']);

        $this->actingAs($this->memberWith([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE, Ability::ENTRIES_PUBLISH]));
        $this->getJson($this->versionUrl('show', $model, $id, ['version' => 1]))->assertOk()->assertJsonPath('may_restore', true);
        $this->post($this->versionUrl('restore', $model, $id, ['version' => 1]), ['current' => 2])->assertInertiaFlash('toast.type', 'success');
        $this->assertSame('One', $entries->get($model, $id)?->fields['title']);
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
