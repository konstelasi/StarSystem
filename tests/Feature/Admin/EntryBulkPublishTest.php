<?php

namespace Tests\Feature\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryCheck;
use App\Entries\EntryChecks;
use App\Entries\EntryManager;
use App\Entries\EntryToCheck;
use App\Entries\EntryWritten;
use App\Models\EntryVersion;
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
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * Several drafts put online, or entries taken offline, each as its own save.
 */
class EntryBulkPublishTest extends TestCase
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

    public function test_each_draft_is_published_as_alone_and_the_rest_are_named_with_why()
    {
        $model = $this->posts();
        $entries = app(EntryManager::class);
        $user = $this->member([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE_OWN, Ability::ENTRIES_PUBLISH]);
        $make = fn (string $title, array $more = [], ?int $by = null) => $entries->create(
            $model,
            ['title' => $title, 'body' => 'Text', 'live' => 0, ...$more],
            $by ?? $user->id,
        );

        $good = $make('Good');
        $bare = $make('No body', ['body' => null]);
        $barred = $make('Barred');
        $online = $make('Online', ['live' => 1]);
        $binned = $make('Binned');
        $moved = $make('Moved on');
        $theirs = $make('Theirs', by: User::factory()->create()->id);
        $this->drain();
        $entries->trash($model, $entries->get($model, $binned));

        app(EntryChecks::class)->add('barred', (new class implements EntryCheck
        {
            public function problems(EntryToCheck $entry): array
            {
                return $entry->fields['title'] === 'Barred' && $entry->fields['live'] === 1 ? ['title' => ['This one is barred.']] : [];
            }
        })::class);

        // The list hands over each entry's version, which changing one raises.
        $versions = [];
        $this->actingAs($user)->get($this->url('admin.models.entries.index', ['model' => $model->id]))
            ->assertInertia(function (Assert $page) use (&$versions) {
                $versions = array_column($page->toArray()['props']['entries'], 'version', 'id');
            });
        $this->assertSame(1, $versions[$moved]);
        $entries->update($model, $moved, [...$entries->get($model, $moved)->fields, 'body' => 'Newer text']);

        $heard = [];
        EntryWritten::listen(function (EntryWritten $event) use (&$heard) {
            $heard[] = [$event->entryId, $event->change->value, $event->by];
        });

        $ids = [$good, $bare, $barred, $online, $binned, $moved, $theirs, 999_999];
        $send = array_map(fn (int $id) => ['id' => $id, 'version' => $versions[$id] ?? 1], $ids);
        $this->post($this->url('admin.models.entries.bulk.publish', ['model' => $model->id]), ['entries' => $send])
            ->assertRedirect()
            ->assertInertiaFlash('toast', ['type' => 'warning', 'message' => '1 entry was published. 7 entries were left as they are, and the list says why.'])
            ->assertInertiaFlash('left.title', '7 entries were not published')
            ->assertInertiaFlash('left.entries.0.name', 'No body')
            ->assertInertiaFlash('left.entries.0.reason', 'The Body field is required.')
            ->assertInertiaFlash('left.entries.1.reason', 'Title: This one is barred.')
            ->assertInertiaFlash('left.entries.2.reason', 'It is already published.')
            ->assertInertiaFlash('left.entries.3.reason', 'It is in the trash.')
            ->assertInertiaFlash('left.entries.3.url', null)
            ->assertInertiaFlash('left.entries.4.reason', 'Someone changed it after you opened the list. Look at it, then try again.')
            ->assertInertiaFlash('left.entries.5.reason', "Your role doesn't allow it for that entry.")
            ->assertInertiaFlash('left.entries.6.name', 'Entry 999999')
            ->assertInertiaFlash('left.entries.6.reason', 'It is no longer there.');

        $live = $entries->get($model, $good);
        $this->assertSame(1, (int) $live->fields['live']);
        $this->assertSame('Text', $live->fields['body']);
        $this->assertSame(2, $entries->version($live));
        $this->assertSame($user->id, $entries->updatedBy($live));
        $this->assertSame(1, EntryVersion::query()->where('entry_id', $good)->count());
        $this->assertSame([[$good, 'updated', $user->id]], $heard);

        foreach ([$bare, $barred, $moved, $theirs] as $draft) {
            $this->assertSame(0, (int) $entries->get($model, $draft)->fields['live']);
        }

        // The redirect is followed, which shows the list of what was left once.
        $this->get($this->url('admin.models.entries.index', ['model' => $model->id]));
        $this->post($this->url('admin.models.entries.bulk.unpublish', ['model' => $model->id]), ['entries' => [['id' => $good, 'version' => 2]]])
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => '1 entry was taken offline.'])
            ->assertInertiaFlashMissing('left');
        $this->assertSame(0, (int) $entries->get($model, $good)->fields['live']);
    }

    public function test_it_takes_the_right_to_publish_a_box_to_tick_and_time()
    {
        $model = $this->posts();
        $entries = app(EntryManager::class);
        $first = $entries->create($model, ['title' => 'First', 'body' => 'Text', 'live' => 0]);
        $second = $entries->create($model, ['title' => 'Second', 'body' => 'Text', 'live' => 0]);
        $at = $this->url('admin.models.entries.bulk.publish', ['model' => $model->id]);
        $send = ['entries' => [['id' => $first, 'version' => 1], ['id' => $second, 'version' => 1]]];

        $this->actingAs($this->member([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE]))->post($at, $send)->assertForbidden();

        $this->actingAs($this->member([Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE, Ability::ENTRIES_PUBLISH]));
        $this->post($at, ['entries' => array_map(fn (int $id) => ['id' => $id, 'version' => 1], range(1, 51))])
            ->assertSessionHasErrors('entries');

        // A save that takes long, so the next entry is not started.
        EntryWritten::listen(fn () => $this->travel(25)->seconds());
        $this->post($at, $send)
            ->assertInertiaFlash('left.entries.0.name', 'Second')
            ->assertInertiaFlash('left.entries.0.reason', 'It was not tried, because the request was running out of time.');
        $this->assertSame(0, (int) $entries->get($model, $second)->fields['live']);

        // Without a published box everything in the model is public already.
        app(PublicAccess::class)->put(new PublicModel($model->id, null));
        $this->post($at, $send)->assertInertiaFlash('toast', ['type' => 'error', 'message' => 'This model has no box that publishes its entries, so nothing was changed.']);
    }

    /**
     * @param  list<string>  $abilities
     */
    private function member(array $abilities): User
    {
        $role = Role::create(['tenant_id' => $this->site->id, 'name' => Str::random(8)]);
        $role->syncAbilities($abilities);
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    private function posts(): SchemaModel
    {
        $box = (string) Str::uuid();
        $result = app(SchemaManager::class)->createModel(new ModelSchema('posts', 'Posts', fields: [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'textarea', required: true),
            new FieldSpec($box, 'live', 'Live', 'checkbox', filterable: true),
        ]));

        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());
        $this->drain();
        app(PublicAccess::class)->put(new PublicModel($result->model->id, $box));

        return $result->model;
    }
}
