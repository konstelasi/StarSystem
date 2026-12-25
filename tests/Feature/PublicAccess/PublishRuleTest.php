<?php

namespace Tests\Feature\PublicAccess;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryChecks;
use App\Models\Role;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\PublicAccess\PublishRule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use StarDust\Read\Entry;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

/**
 * Who may decide what the public sees. No entry is read or written here, so
 * none of it needs StarDust.
 */
class PublishRuleTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    private SchemaModel $posts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
        $this->posts = SchemaModel::create(['stardust_model_id' => 9801, 'slug' => 'posts', 'label' => 'Posts']);
    }

    /**
     * @param  list<string>  $abilities
     * @param  array<int, list<string>>  $models
     */
    private function person(array $abilities, array $models = []): User
    {
        $role = Role::create(['tenant_id' => 1, 'name' => Str::random(12)]);
        $role->syncAbilities($abilities);
        $role->syncModelAbilities($models);
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    private function open(bool $withBox): void
    {
        $box = $withBox ? SchemaField::create([
            'id' => (string) Str::uuid(), 'model_id' => $this->posts->id, 'key' => 'live', 'label' => 'Live', 'type' => 'checkbox', 'filterable' => true, 'position' => 1,
        ]) : null;

        $this->defaultSite()->update(['settings' => ['public_access' => ['models' => [['model_id' => $this->posts->id, 'published_field' => $box?->id]]]]]);
        $this->asSite($this->defaultSite());
        $this->posts->unsetRelation('fields');
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>|null  $stored
     * @return list<string> The keys something is wrong with.
     */
    private function problems(User $by, array $fields, ?array $stored = null): array
    {
        return array_keys(app(EntryChecks::class)->problems($this->posts, $fields, $stored === null ? null : $this->entry($stored), $by));
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function entry(array $fields): Entry
    {
        return new Entry(7, 1, 9801, $fields, CarbonImmutable::now(), null);
    }

    private function rule(): PublishRule
    {
        return app(PublishRule::class);
    }

    public function test_without_publish_an_entry_starts_as_a_draft_and_its_box_stays_as_it_was()
    {
        $this->open(withBox: true);
        $writer = $this->person([Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE]);

        $this->assertSame([], $this->problems($writer, ['title' => 'a']));
        $this->assertSame([], $this->problems($writer, ['live' => 0]));
        $this->assertSame(['fields.live'], $this->problems($writer, ['live' => 1]));

        $this->assertSame([], $this->problems($writer, ['title' => 'b', 'live' => 0], ['title' => 'a', 'live' => 0]));
        $this->assertSame(['fields.live'], $this->problems($writer, ['title' => 'a', 'live' => 1], ['title' => 'a']));

        $this->assertSame('live', $this->rule()->lockedKey($this->posts, $writer));
    }

    public function test_without_publish_a_published_entry_stays_as_it_is()
    {
        $this->open(withBox: true);
        $writer = $this->person([Ability::ENTRIES_UPDATE]);

        $this->assertSame(['publish'], $this->problems($writer, ['title' => 'b', 'live' => 1], ['title' => 'a', 'live' => 1]));
        $this->assertSame(['publish'], $this->problems($writer, ['title' => 'a', 'live' => 0], ['title' => 'a', 'live' => 1]));
        $this->assertSame([], $this->problems($this->person([Ability::ENTRIES_UPDATE, Ability::ENTRIES_PUBLISH]), ['live' => 0], ['live' => 1]));
    }

    public function test_a_published_entry_leaves_the_trash_with_its_box_unticked()
    {
        $this->open(withBox: true);
        $writer = $this->person([Ability::ENTRIES_RESTORE]);
        $publisher = $this->person([Ability::ENTRIES_RESTORE, Ability::ENTRIES_PUBLISH]);
        $published = ['title' => 'a', 'live' => 1, '_trashed' => 1700000000];

        $this->assertSame([], $this->problems($writer, $published, $published));
        $this->assertSame('live', $this->rule()->keyToUntick($this->posts, $this->entry($published), $writer));
        $this->assertNull($this->rule()->keyToUntick($this->posts, $this->entry($published), $publisher));
        $this->assertNull($this->rule()->keyToUntick($this->posts, $this->entry([...$published, 'live' => 0]), $writer));
        $this->assertFalse($this->rule()->isPublished($this->posts, $this->entry($published)));
        $this->assertTrue($this->rule()->isPublished($this->posts, $this->entry(['live' => 1])));
    }

    public function test_publish_can_be_held_for_one_model()
    {
        $this->open(withBox: true);
        $editor = $this->person([Ability::ENTRIES_CREATE], [$this->posts->id => [Ability::ENTRIES_PUBLISH]]);
        $other = $this->person([Ability::ENTRIES_CREATE], [SchemaModel::create(['stardust_model_id' => 9802, 'slug' => 'pages', 'label' => 'Pages'])->id => [Ability::ENTRIES_PUBLISH]]);

        $this->assertSame([], $this->problems($editor, ['live' => 1]));
        $this->assertNull($this->rule()->lockedKey($this->posts, $editor));
        $this->assertSame(['fields.live'], $this->problems($other, ['live' => 1]));
    }

    public function test_in_a_public_model_without_a_box_every_change_is_publishing()
    {
        $this->open(withBox: false);
        $writer = $this->person([Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE]);

        $this->assertSame(['publish'], $this->problems($writer, ['title' => 'a']));
        $this->assertSame(['publish'], $this->problems($writer, ['title' => 'b'], ['title' => 'a']));
        // It has no box to untick, so it can't come back as a draft.
        $this->assertSame(['publish'], $this->problems($writer, ['title' => 'a'], ['title' => 'a', '_trashed' => 1700000000]));
        $this->assertSame([], $this->problems($this->person([Ability::ENTRIES_CREATE, Ability::ENTRIES_PUBLISH]), ['title' => 'a']));
    }

    public function test_a_private_model_has_nothing_to_publish()
    {
        $writer = $this->person([Ability::ENTRIES_CREATE]);

        $this->assertSame([], $this->problems($writer, ['live' => 1]));
        $this->assertNull($this->rule()->lockedKey($this->posts, $writer));
    }
}
