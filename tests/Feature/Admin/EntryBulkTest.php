<?php

namespace Tests\Feature\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Models\Role;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Concerns\CrossSite;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * Several entries at once, each asked about as if it were the only one.
 */
class EntryBulkTest extends TestCase
{
    use CrossSite, ManagesTestModels, RefreshDatabase, UsesStarDust, WithWebsiteModule;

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

    public function test_what_may_be_done_is_done_and_the_rest_is_left_with_a_reason()
    {
        $model = $this->notes();
        $entries = app(EntryManager::class);
        $role = Role::create(['tenant_id' => $this->site->id, 'name' => 'Custom']);
        $role->syncAbilities([Ability::ENTRIES_VIEW, Ability::ENTRIES_TRASH_OWN, Ability::ENTRIES_RESTORE, Ability::ENTRIES_DELETE]);
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        $mine = $entries->create($model, ['title' => 'Mine', 'published' => 1], $user->id);
        $theirs = $entries->create($model, ['title' => 'Theirs', 'published' => 0]);
        $this->drain();
        app(PublicAccess::class)->put(new PublicModel($model->id, $model->fields->firstWhere('key', 'published')->id));

        $this->act($user, $model, 'trash', [$mine, $theirs, 999_999], 'warning',
            "1 entry was moved to the trash. 2 entries were left as they are. Your role doesn't allow it for that entry (1 entry). It is no longer there (1 entry).");
        $this->assertTrue($entries->isTrashed($entries->get($model, $mine)));
        $this->assertFalse($entries->isTrashed($entries->get($model, $theirs)));

        // Without the ability to publish it comes back as a draft, as alone.
        $this->act($user, $model, 'restore', [$mine], 'success',
            '1 entry was restored. 1 came back as a draft, because you may not publish entries of this model.');
        $this->assertSame(0, (int) $entries->get($model, $mine)->fields['published']);

        // Only from the trash.
        $entries->trash($model, $entries->get($model, $theirs));
        $this->act($user, $model, 'destroy', [$mine, $theirs], 'warning',
            '1 entry was deleted for good. 1 entry was left as it is. It is not in the trash (1 entry).');
        $this->assertNull($entries->get($model, $theirs));
        $this->assertNotNull($entries->get($model, $mine));

        $this->actingAs($user)->post($this->url('admin.models.entries.bulk.trash', ['model' => $model->id]), ['ids' => range(1, 51)])
            ->assertSessionHasErrors('ids');
    }

    public function test_entries_are_not_waited_for_one_after_another_while_someone_else_saves()
    {
        // A restore only waits its turn when something checks entries, as this module does.
        $this->loadWebsiteModule();

        $model = $this->notes();
        $entries = app(EntryManager::class);
        $ids = [];

        foreach (['One', 'Two', 'Three', 'Four'] as $title) {
            $ids[] = $id = $entries->create($model, ['title' => $title]);
            $entries->trash($model, $entries->get($model, $id));
        }

        $this->assertTrue(Cache::lock("entry-checks:{$model->id}", 600)->get());
        Sleep::fake(syncWithCarbon: true);

        $this->act(User::factory()->create(), $model, 'restore', $ids, 'error',
            'No entry was restored. 4 entries were left as they are. Someone else was saving it (2 entries). It was not tried, because others were saving entries (2 entries).');
    }

    /**
     * @param  list<int>  $ids
     */
    private function act(User $as, SchemaModel $model, string $action, array $ids, string $type, string $message): void
    {
        $this->actingAs($as)->post($this->url("admin.models.entries.bulk.{$action}", ['model' => $model->id]), ['ids' => $ids])
            ->assertRedirect()
            ->assertInertiaFlash('toast', ['type' => $type, 'message' => $message]);
    }

    private function notes(): SchemaModel
    {
        $field = fn (string $key, string $type) => new FieldSpec((string) Str::uuid(), $key, Str::headline($key), $type, [], filterable: true);
        $result = app(SchemaManager::class)->createModel(new ModelSchema('notes', 'Notes', fields: [
            $field('title', 'text'),
            $field('published', 'checkbox'),
        ]));

        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());

        return $result->model;
    }
}
