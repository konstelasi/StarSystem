<?php

namespace Tests\Feature\Api;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\Access\SiteAccess;
use App\Api\RepeatMarks;
use App\Entries\EntryChangedException;
use App\Entries\EntryManager;
use App\Entries\EntryRestorer;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\SchemaChange;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\Operations\RenameField;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use App\StarDust\StarDustService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use StarDust\Read\Entry;
use Tests\Concerns\MakesApiContent;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * Whole scenarios, because a StarDust test costs a set-up and a drain however
 * small. The bodies are the examples the contract shows.
 */
class WriteEntriesTest extends TestCase
{
    use MakesApiContent, RefreshDatabase, UsesStarDust;

    private const EVERYTHING = [Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE, Ability::ENTRIES_TRASH, Ability::ENTRIES_RESTORE, Ability::ENTRIES_DELETE, Ability::ENTRIES_PUBLISH];

    public function test_an_entry_from_its_creation_to_its_end()
    {
        $this->openBakery();
        $photo = $this->photo();
        $rina = $this->add($this->authors, ['name' => 'Rina Santoso']);
        $key = $this->keyFor([$this->posts->id => self::EVERYTHING, $this->authors->id => [KeyAbility::ENTRIES_VIEW_PUBLISHED]]);

        // Created as a draft.
        $body = ['fields' => ['title' => 'Hello', 'body' => '<p>We bake at five.</p>', 'starts_at' => '2026-12-31T17:00:00+07:00', 'author' => $rina, 'cover' => $photo->uuid]];
        $created = $this->api('POST', 'entries/posts', $body, $key)->assertCreated();
        $id = $created->json('data.id');
        $created->assertHeader('Location', "http://{$this->site->domains[0]}/api/v1/entries/posts/{$id}")
            ->assertJsonPath('data.published', false)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.fields.starts_at', '2026-12-31T10:00:00Z')
            ->assertJsonPath('data.fields.author', ['id' => $rina, 'label' => 'Rina Santoso'])
            ->assertJsonPath('data.fields.cover.id', $photo->uuid)
            ->assertJsonPath('data.fields.price', null);
        $this->assertStringContainsString('no-store', (string) $created->headers->get('Cache-Control'));

        // Corrected and published, and everything else stays.
        $changed = $this->api('PATCH', "entries/posts/{$id}", ['version' => 1, 'fields' => ['title' => 'Hello again', 'published' => true]], $key)->assertOk();
        $changed->assertJsonPath('data.version', 2)->assertJsonPath('data.published', true)->assertJsonPath('data.fields.title', 'Hello again')->assertJsonPath('data.fields.author.id', $rina);
        $this->api('GET', "entries/posts/{$id}")->assertOk()->assertJsonPath('data.fields', $changed->json('data.fields'));

        // What came out can be sent back, and changes nothing.
        $this->api('PATCH', "entries/posts/{$id}", ['fields' => $changed->json('data.fields')], $key)->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.updated_at', $changed->json('data.updated_at'));

        // An outdated version is refused, and none at all saves over it.
        $this->assertRefused($this->api('PATCH', "entries/posts/{$id}", ['version' => 1, 'fields' => ['title' => 'Old']], $key), 409, 'version_conflict', '/body/version', ['version' => 2]);
        $this->api('PATCH', "entries/posts/{$id}", ['fields' => ['price' => 8]], $key, ['X-HTTP-Method-Override' => 'PATCH'])->assertOk()->assertJsonPath('data.version', 3)->assertJsonPath('data.fields.price', 8);

        $this->refusesWhatIsWrong($id, $key, $photo->uuid);

        // Out and back, twice each, and then for good.
        $this->assertRefused($this->api('DELETE', "entries/posts/{$id}", key: $key), 409, 'entry_not_in_trash', '/path/id');
        $this->api('POST', "entries/posts/{$id}/trash", key: $key)->assertOk()->assertJsonPath('data.published', false);
        $at = $this->api('POST', "entries/posts/{$id}/trash", key: $key)->assertOk()->json('data.trashed_at');
        $this->assertNotNull($at);
        $this->assertRefused($this->api('PATCH', "entries/posts/{$id}", ['fields' => ['title' => 'No']], $key), 409, 'entry_in_trash', '/path/id');
        $back = $this->api('POST', "entries/posts/{$id}/restore", key: $key)->assertOk()->assertJsonPath('data.published', true)->assertJsonPath('data.version', 3);
        $this->assertArrayNotHasKey('notice', $back->json());
        $this->api('POST', "entries/posts/{$id}/restore", key: $key)->assertOk();
        $this->api('POST', "entries/posts/{$id}/trash", key: $key)->assertOk();
        // A host that lets only GET and POST through.
        $gone = $this->api('POST', "entries/posts/{$id}", key: $key, headers: ['X-HTTP-Method-Override' => 'DELETE'])->assertNoContent();
        $this->assertSame('', $gone->getContent());
        $this->api('GET', "entries/posts/{$id}", key: $key)->assertNotFound();
        $this->api('DELETE', "entries/posts/{$id}", key: $key)->assertNotFound();

        $this->repeatsSafely($key);
    }

    public function test_entries_wait_for_a_rename_that_was_only_half_recorded()
    {
        $this->openBakery();
        $id = $this->add($this->posts, ['title' => 'Hello', 'body' => 'World']);
        $key = $this->keyFor([$this->posts->id => self::EVERYTHING]);
        $this->drain();

        $body = $this->posts->fields()->where('key', 'body')->firstOrFail();
        $batch = (string) Str::uuid();
        $rename = new RenameField($body->id, $body->stardust_field_id, 'Body', 'body', 'text');
        SchemaChange::create(['batch' => $batch, 'model_id' => $this->posts->id, 'op' => 'rename', 'field_id' => $body->id, 'payload' => $rename->payload(), 'status' => SchemaChange::FAILED]);
        app(StarDustService::class)->renameField($this->posts->stardust_model_id, $body->stardust_field_id, 'text');
        $this->drain();

        $this->assertRefused($this->api('PATCH', "entries/posts/{$id}", ['fields' => ['title' => 'Changed']], $key), 503, 'temporarily_unavailable');
        $this->assertRefused($this->api('POST', 'entries/posts', ['fields' => ['title' => 'New']], $key), 503, 'temporarily_unavailable');

        $entries = app(EntryManager::class);
        $this->assertSame(['Hello', 'World'], [$entries->get($this->posts, $id)?->fields['title'], $entries->get($this->posts, $id)?->fields['text']]);
        $this->assertCount(1, $entries->page($this->posts)->rows);

        $this->api('POST', "entries/posts/{$id}/trash", key: $key)->assertOk();
        $this->assertRefused($this->api('POST', "entries/posts/{$id}/restore", key: $key), 503, 'temporarily_unavailable');

        $this->assertSame(SaveResult::DONE, app(SchemaManager::class)->retry($batch)->status);
        $this->api('POST', "entries/posts/{$id}/restore", key: $key)->assertOk()->assertJsonPath('data.fields.text', 'World');

        $this->api('PATCH', "entries/posts/{$id}", ['fields' => ['title' => 'Changed']], $key)->assertOk()->assertJsonPath('data.fields.text', 'World');
    }

    private function refusesWhatIsWrong(int $id, string $key, string $photo): void
    {
        $this->api('POST', 'entries/posts', ['fields' => ['price' => 'cheap']], $key)->assertUnprocessable()->assertExactJson([
            'code' => 'validation_failed',
            'message' => 'Price must be a number.',
            'pointer' => '/body/fields/price',
            'details' => ['errors' => [
                ['pointer' => '/body/fields/price', 'message' => 'Price must be a number.'],
                ['pointer' => '/body/fields/title', 'message' => 'Title is required.'],
            ]],
        ]);

        foreach ([
            [['titel' => 'x'], '/body/fields/titel', 'This model has no field "titel".'],
            [['title' => null], '/body/fields/title', 'Title is required.'],
            [['title' => 5], '/body/fields/title', 'Title must be text.'],
            [['price' => '12.5'], '/body/fields/price', 'Price must be a number.'],
            [['published' => 1], '/body/fields/published', 'Published must be true or false.'],
            [['starts_at' => '2026-12-31T17:00:00'], '/body/fields/starts_at', 'Starts at must be a date and time with an offset, such as 2026-12-31T17:00:00+07:00.'],
            [['event_day' => '2026-02-31'], '/body/fields/event_day', 'Event day must be a date such as 2026-12-31.'],
            [['tags' => ['bread', 'cake']], '/body/fields/tags/1', 'Tags must be one of its options.'],
            [['tags' => 'bread'], '/body/fields/tags', 'Tags must be a list.'],
            [['author' => 999999999], '/body/fields/author', "Entry 999999999 can't be linked. Pick another or clear it."],
            [['cover' => substr($photo, 0, -4).'0000'], '/body/fields/cover', 'The selected file does not exist.'],
        ] as [$fields, $pointer, $message]) {
            $this->api('PATCH', "entries/posts/{$id}", ['fields' => $fields], $key)->assertUnprocessable()->assertJsonPath('pointer', $pointer)->assertJsonPath('message', $message);
        }

        $this->assertRefused($this->api('PATCH', "entries/posts/{$id}", ['version' => 'x', 'fields' => ['title' => 'x']], $key), 422, 'validation_failed', '/body/version');
        $this->assertRefused($this->api('PATCH', "entries/posts/{$id}", ['field' => []], $key), 400, 'request_malformed', '/body/field');
        $this->assertRefused($this->api('POST', "entries/posts/{$id}/trash", ['why' => 1], $key), 400, 'request_malformed', '/body/why');
        $this->assertRefused($this->api('POST', 'entries/posts?key=ssk_x', ['fields' => []], $key), 400, 'query_invalid', '/query/key');
        $this->assertRefused($this->api('PUT', "entries/posts/{$id}", ['fields' => []], $key), 405, 'method_not_allowed');

        $raw = fn (string $content, string $type = 'application/json') => $this->call('POST', "http://{$this->site->domains[0]}/api/v1/entries/posts", server: ['HTTP_AUTHORIZATION' => "Bearer {$key}", 'CONTENT_TYPE' => $type], content: $content);
        $this->assertRefused($raw('{"fields":'), 400, 'request_malformed', '/body');
        $this->assertRefused($raw('[1]'), 400, 'request_malformed', '/body');
        $this->assertRefused($raw('title=x', 'application/x-www-form-urlencoded'), 415, 'content_type_unsupported', '/header/Content-Type', ['expected' => 'application/json']);
    }

    private function repeatsSafely(string $key): void
    {
        $body = ['fields' => ['title' => 'Once']];
        $first = $this->api('POST', 'entries/posts', $body, $key, ['Idempotency-Key' => 'order-1'])->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $again = $this->api('POST', 'entries/posts', $body, $key, ['Idempotency-Key' => 'order-1'])->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->getContent(), $again->getContent());
        $this->assertSame($first->headers->get('Location'), $again->headers->get('Location'));

        $this->assertRefused($this->api('POST', 'entries/posts', ['fields' => ['title' => 'Twice']], $key, ['Idempotency-Key' => 'order-1']), 409, 'repeat_mismatch', '/header/Idempotency-Key');
        $this->assertRefused($this->api('POST', 'entries/posts', $body, $key, ['Idempotency-Key' => 'two words']), 400, 'request_malformed', '/header/Idempotency-Key');

        // One that was refused left nothing behind.
        $this->api('POST', 'entries/posts', ['fields' => ['price' => 1]], $key, ['Idempotency-Key' => 'order-2'])->assertUnprocessable();
        $this->api('POST', 'entries/posts', $body, $key, ['Idempotency-Key' => 'order-2'])->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

        // The server stopped before the answer was written down.
        DB::table('ss_api_repeats')->update(['status' => null, 'answer' => null]);
        $this->assertRefused($this->api('POST', 'entries/posts', $body, $key, ['Idempotency-Key' => 'order-1']), 409, 'repeat_in_progress');
        $this->travel(121)->seconds();
        $second = $this->api('POST', 'entries/posts', $body, $key, ['Idempotency-Key' => 'order-1'])->assertCreated();
        $this->assertNotSame($first->json('data.id'), $second->json('data.id'));

        $this->travel(25)->hours();
        $this->assertSame(2, app(RepeatMarks::class)->prune());
    }

    public function test_a_new_entry_without_an_address_gets_one_from_its_title()
    {
        $this->openBakery();
        $title = (string) Str::uuid();
        $pages = $this->contentModel('pages', [
            new FieldSpec($title, 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'slug', 'Address', 'text', ['fill_from' => $title], required: true),
        ]);
        $key = $this->keyFor([$pages->id => self::EVERYTHING]);

        $this->api('GET', 'models/pages', key: $key)->assertOk()->assertJsonPath('data.fields.1.settings.fill_from', 'title');

        $id = $this->api('POST', 'entries/pages', ['fields' => ['title' => 'Crème brûlée']], $key)->assertCreated()->assertJsonPath('data.fields.slug', 'creme-brulee')->json('data.id');
        $this->api('POST', 'entries/pages', ['fields' => ['title' => 'Other', 'slug' => 'mine']], $key)->assertCreated()->assertJsonPath('data.fields.slug', 'mine');
        $this->assertRefused($this->api('POST', 'entries/pages', ['fields' => ['title' => '日本語']], $key), 422, 'validation_failed', '/body/fields/slug');

        // Without the module of its type a value can be sent back and not changed.
        $pages->fields()->where('key', 'slug')->update(['type' => 'web.address']);
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['title' => 'Flan', 'slug' => 'creme-brulee']], $key)->assertOk();
        $this->assertRefused($this->api('PATCH', "entries/pages/{$id}", ['fields' => ['slug' => 'flan']], $key), 422, 'validation_failed', '/body/fields/slug');
        $pages->fields()->where('key', 'slug')->update(['type' => 'text']);

        // A later title leaves the address, and an address can't be emptied to get a new one.
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['title' => 'Custard']], $key)->assertOk()->assertJsonPath('data.fields.slug', 'creme-brulee');
        $this->assertRefused($this->api('PATCH', "entries/pages/{$id}", ['fields' => ['slug' => null]], $key), 422, 'validation_failed', '/body/fields/slug');
    }

    public function test_what_a_key_may_not_do()
    {
        $this->openBakery();
        $order = $this->add($this->orders, ['buyer' => 'Budi']);
        $rina = $this->add($this->authors, ['name' => 'Rina']);
        $public = $this->add($this->posts, ['title' => 'Public', 'published' => 1, 'order' => $order]);
        $draft = $this->add($this->posts, ['title' => 'Draft', 'order' => $order]);

        // Without a key, and with one for other things.
        $this->assertRefused($this->api('POST', 'entries/posts', ['fields' => ['title' => 'x']]), 401, 'key_required', '/header/Authorization')->assertHeader('WWW-Authenticate', 'Bearer');
        $this->api('POST', 'entries/orders', ['fields' => []])->assertNotFound();
        $form = $this->keyFor([$this->orders->id => [Ability::ENTRIES_CREATE], $this->posts->id => [KeyAbility::ENTRIES_VIEW_PUBLISHED]]);
        $this->assertRefused($this->api('POST', 'entries/posts', ['fields' => ['title' => 'x']], $form), 403, 'permission_denied', null, ['permission' => 'create']);

        // A form that may only create learns the id and nothing it can't read.
        $sent = $this->api('POST', 'entries/orders', ['fields' => ['buyer' => 'Sari']], $form)->assertCreated();
        $this->assertSame(['id', 'model', 'published', 'created_at', 'updated_at', 'trashed_at', 'version'], array_keys($sent->json('data')));

        // Writes everything and publishes nothing.
        $writer = $this->keyFor([$this->posts->id => array_values(array_diff(self::EVERYTHING, [Ability::ENTRIES_PUBLISH])), $this->authors->id => array_values(array_diff(self::EVERYTHING, [Ability::ENTRIES_PUBLISH]))]);
        $publish = ['permission' => 'publish'];
        $this->assertRefused($this->api('PATCH', "entries/posts/{$public}", ['fields' => ['title' => 'x']], $writer), 403, 'permission_denied', '/path/id', $publish)
            ->assertJsonPath('message', 'This entry is published, and this key may not publish. Ask someone who may.');
        $this->assertRefused($this->api('PATCH', "entries/posts/{$draft}", ['fields' => ['published' => true]], $writer), 403, 'permission_denied', '/body/fields/published', $publish);
        $this->assertRefused($this->api('POST', 'entries/posts', ['fields' => ['title' => 'x', 'published' => true]], $writer), 403, 'permission_denied', '/body/fields/published', $publish);
        $this->assertRefused($this->api('POST', 'entries/authors', ['fields' => ['name' => 'x']], $writer), 403, 'permission_denied', '/path/model', $publish);
        $this->api('PATCH', "entries/posts/{$draft}", ['fields' => ['title' => 'Better', 'published' => false]], $writer)->assertOk()->assertJsonPath('data.version', 2);

        // It can take a published entry down, which then comes back as a draft.
        $this->api('POST', "entries/posts/{$public}/trash", key: $writer)->assertOk();
        $back = $this->api('POST', "entries/posts/{$public}/restore", key: $writer)->assertOk();
        $this->assertSame([false, false, 2, null], [$back->json('data.published'), $back->json('data.fields.published'), $back->json('data.version'), $back->json('data.trashed_at')]);
        $this->assertSame('Restored as unpublished, because this key may not publish.', $back->json('notice'));
        $entries = app(EntryManager::class);
        $this->assertSame(ApiKey::query()->max('id'), $entries->updatedByKey($entries->get($this->posts, $public)));
        $this->api('GET', "entries/posts/{$public}")->assertNotFound();
        $this->api('POST', "entries/authors/{$rina}/trash", key: $writer)->assertOk();
        $this->assertRefused($this->api('POST', "entries/authors/{$rina}/restore", key: $writer), 403, 'permission_denied', '/path/id', $publish);

        // It can't see orders, so it can keep that link and not change it.
        $this->api('PATCH', "entries/posts/{$draft}", ['fields' => ['order' => ['id' => $order, 'label' => null]]], $writer)->assertOk()->assertJsonPath('data.version', 2);
        $this->assertRefused($this->api('PATCH', "entries/posts/{$draft}", ['fields' => ['order' => null]], $writer), 403, 'permission_denied', '/body/fields/order', ['permission' => 'see_published']);
        // A trashed author can't be linked, with the answer for one that never was.
        $this->api('PATCH', "entries/posts/{$draft}", ['fields' => ['author' => $rina]], $writer)->assertUnprocessable()->assertJsonPath('message', "Entry {$rina} can't be linked. Pick another or clear it.");

        // Only its own entries, and others only as far as it sees them.
        $own = $this->keyFor([$this->posts->id => [KeyAbility::ENTRIES_VIEW_PUBLISHED, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE_OWN, Ability::ENTRIES_PUBLISH]]);
        $mine = $this->api('POST', 'entries/posts', ['fields' => ['title' => 'Mine', 'published' => true]], $own)->assertCreated()->json('data.id');
        $this->api('PATCH', "entries/posts/{$mine}", ['fields' => ['published' => false]], $own)->assertOk()->assertJsonMissingPath('data.fields');
        $this->api('PATCH', "entries/posts/{$draft}", ['fields' => ['title' => 'x']], $own)->assertNotFound();
        app(EntryManager::class)->update($this->posts, $draft, ['title' => 'Now public', 'published' => 1]);
        $this->assertRefused($this->api('PATCH', "entries/posts/{$draft}", ['fields' => ['title' => 'x']], $own), 403, 'permission_denied', '/path/id', ['permission' => 'edit']);

        // The key is the author, and the history names it.
        $stored = $this->entry($this->posts, $mine);
        $this->assertNotNull(app(EntryManager::class)->createdBy($stored));
        $this->assertNotNull(app(EntryManager::class)->updatedByKey($stored));
    }

    public function test_a_restore_decided_from_an_old_copy_writes_nothing()
    {
        $this->openBakery();
        $entries = app(EntryManager::class);
        $restorer = app(EntryRestorer::class);
        $publisher = $this->account(Role::ADMINISTRATOR);
        $reader = $this->account(Role::VIEWER);

        // Somebody who may publish brought it back while the other waited.
        $post = $this->add($this->posts, ['title' => 'Public', 'published' => 1]);
        $entries->trash($this->posts, $this->entry($this->posts, $post));
        $old = $this->entry($this->posts, $post);
        $restorer->restore($this->posts, $old, $publisher);

        $this->assertThrows(fn () => $restorer->restore($this->posts, $old, $reader), EntryChangedException::class);
        $this->assertSame(1, (int) $this->entry($this->posts, $post)->fields['published']);

        // A draft that was since restored, published and trashed again.
        $draft = $this->add($this->posts, ['title' => 'Draft']);
        $entries->trash($this->posts, $this->entry($this->posts, $draft));
        $old = $this->entry($this->posts, $draft);
        $restorer->restore($this->posts, $old, $publisher);
        $entries->update($this->posts, $draft, ['title' => 'Draft', 'published' => 1]);
        $entries->trash($this->posts, $this->entry($this->posts, $draft));

        $this->assertThrows(fn () => $restorer->restore($this->posts, $old, $reader), EntryChangedException::class);
        $this->assertTrue($entries->isTrashed($this->entry($this->posts, $draft)));
    }

    public function test_a_save_between_the_read_and_the_trash_stops_the_trash()
    {
        $this->openBakery();
        $entries = app(EntryManager::class);
        $post = $this->add($this->posts, ['title' => 'Read']);
        $read = $this->entry($this->posts, $post);
        $entries->update($this->posts, $post, ['title' => 'Saved since']);

        $this->assertThrows(fn () => $entries->trash($this->posts, $read, basedOn: $entries->version($read)), EntryChangedException::class);
        $this->assertFalse($entries->isTrashed($this->entry($this->posts, $post)));
    }

    private function account(string $role): User
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn($role)->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    private function entry(SchemaModel $model, int $id): Entry
    {
        return app(EntryManager::class)->get($model, $id) ?? $this->fail("Entry {$id} is gone.");
    }

    /**
     * @param  array<string, mixed>|null  $details
     */
    private function assertRefused(TestResponse $response, int $status, string $code, ?string $pointer = null, ?array $details = null): TestResponse
    {
        $response->assertStatus($status)->assertJsonPath('code', $code);

        if ($pointer !== null) {
            $response->assertJsonPath('pointer', $pointer);
        }

        if ($details !== null) {
            $response->assertJsonPath('details', $details);
        }

        return $response;
    }
}
