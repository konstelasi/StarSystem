<?php

namespace Tests\Feature\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * An entry's way through the admin for someone who writes and may not publish.
 */
class EntryPublishTest extends TestCase
{
    use CrossSite, ManagesTestModels, RefreshDatabase, UsesStarDust;

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_a_writer_saves_drafts_and_never_puts_one_online()
    {
        config(['starsystem.multisite' => true]);
        $box = (string) Str::uuid();
        $result = $this->manager()->createModel(new ModelSchema('posts', 'Posts', fields: [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec($box, 'live', 'Live', 'checkbox', filterable: true),
        ]));
        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());
        $model = $result->model;
        $this->site->update(['settings' => ['public_access' => ['models' => [['model_id' => $model->id, 'published_field' => $box]]]]]);

        $role = Role::create(['tenant_id' => $this->site->id, 'name' => 'Writer']);
        $role->syncAbilities([Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE, Ability::ENTRIES_TRASH, Ability::ENTRIES_RESTORE]);
        $writer = User::factory()->create();
        SiteUser::query()->where('user_id', $writer->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();
        $this->actingAs($writer);

        $entries = app(EntryManager::class);
        $at = fn (string $route, ?int $entry = null) => $this->url($route, array_filter(['model' => $model->id, 'entry' => $entry]));

        $this->post($at('admin.models.entries.store'), ['fields' => ['title' => 'Mine', 'live' => 1]])->assertSessionHasErrors('fields.live');
        $this->post($at('admin.models.entries.store'), ['fields' => ['title' => 'Mine', 'live' => 0]])->assertSessionHasNoErrors();
        $draft = $entries->page($model)->rows[0]->id;

        $this->get($at('admin.models.entries.edit', $draft))->assertInertia(fn (Assert $page) => $page
            ->where('publishLocked', 'live')
            ->where('entry.can_update', true)
            ->where('entry.published', false));
        $this->put($at('admin.models.entries.update', $draft), ['fields' => ['title' => 'Better', 'live' => 0]])->assertSessionHasNoErrors();

        // Somebody who may publish has put this one online.
        $live = $entries->create($model, ['title' => 'Online', 'live' => 1]);

        $this->get($at('admin.models.entries.edit', $live))->assertInertia(fn (Assert $page) => $page
            ->where('entry.can_update', false)
            ->where('entry.published', true)
            ->has('entry.refused'));
        $this->put($at('admin.models.entries.update', $live), ['fields' => ['title' => 'Changed', 'live' => 1]])->assertSessionHasErrors('publish');
        $this->assertSame('Online', $entries->get($model, $live)->fields['title']);

        $this->post($at('admin.models.entries.trash.store', $live))->assertSessionHasNoErrors();
        $this->post($at('admin.models.entries.restore', $live))->assertInertiaFlash('toast.type', 'warning');

        $back = $entries->get($model, $live);
        $this->assertFalse($entries->isTrashed($back));
        $this->assertSame('Online', $back->fields['title']);
        $this->assertSame(0, (int) $back->fields['live']);
    }
}
