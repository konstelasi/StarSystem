<?php

namespace Tests\Feature\Entries;

use App\Entries\EntryManager;
use App\Entries\EntryWritten;
use App\Models\EntryVersion;
use App\Models\SchemaModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use App\Sites\CurrentSite;
use App\StarDust\StarDustService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PDO;
use PDOStatement;
use StarDust\Exception\RetypeInProgressException;
use StarDust\Filter\Ast\LeafNode;
use StarDust\Read\Entry;
use Tests\Concerns\CrossSite;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

class EntryManagerTest extends TestCase
{
    use CrossSite, RefreshDatabase, UsesStarDust;

    public function test_create_writes_the_trash_flag_unset()
    {
        $model = $this->registerModel('articles');

        $entryId = $this->manager()->create($model, ['title' => 'Hello']);
        $entry = $this->manager()->get($model, $entryId);

        $this->assertSame('Hello', $entry->fields['title']);
        $this->assertSame(0, $entry->fields[EntryManager::TRASH_FIELD]);
    }

    public function test_an_entry_that_was_stored_is_not_failed_by_its_indexing()
    {
        $model = $this->registerModel('articles');
        $real = app(StarDustService::class);
        $this->app->instance(StarDustService::class, new class($this->app, app(CurrentSite::class)) extends StarDustService
        {
            public function promoteField(int $modelId, int $fieldId): void
            {
                throw new RetypeInProgressException('Another request is promoting it.');
            }
        });
        $announced = [];
        EntryWritten::listen(function (EntryWritten $event) use (&$announced) {
            $announced[] = $event->entryId;
        });

        $entryId = $this->manager()->create($model, ['title' => 'Hello'], userId: 1);

        $this->assertSame('Hello', $this->manager()->get($model, $entryId)->fields['title']);
        $this->assertSame([$entryId], $announced);

        $this->app->instance(StarDustService::class, $real);
        $this->manager()->create($model, ['title' => 'Again'], userId: 1);
        $this->drain();

        $this->assertTrue($this->trashIndexed($model));
    }

    public function test_an_entry_with_a_value_its_field_no_longer_takes_can_be_trashed_and_restored()
    {
        $schema = app(SchemaManager::class);
        $price = (string) Str::uuid();
        $model = $schema->createModel(new ModelSchema('products', 'Products', fields: [
            new FieldSpec($price, 'price', 'Price', 'number', filterable: true),
        ]))->model;
        $odd = $this->manager()->create($model, ['price' => 1.5]);
        $whole = $this->manager()->create($model, ['price' => 2]);
        $this->drain();

        $change = fn (array $changes) => new ModelSchema('products', 'Products', fields: [
            ModelSchema::fromModel($model->refresh())->field($price)->with($changes),
        ]);
        $this->assertSame(SaveResult::DONE, $schema->save($model, $change(['settings' => ['whole' => true]]))->status);
        $this->drain();
        $model->load('fields');

        $this->manager()->trash($model, $this->manager()->get($model, $odd));
        $trashed = $this->manager()->get($model, $odd);
        $this->assertTrue($this->manager()->isTrashed($trashed));
        $this->assertEquals([$price => 1.5], $trashed->fields[EntryManager::SET_ASIDE_FIELD]);

        $this->assertSame(SaveResult::DONE, $schema->save($model, $change(['key' => 'cost']))->status);
        $this->drain();
        $model->load('fields');

        $this->assertSame(['Price' => '1.5'], $this->manager()->restore($model, $this->manager()->get($model, $odd)));
        $restored = $this->manager()->get($model, $odd);
        $this->assertFalse($this->manager()->isTrashed($restored));
        $this->assertNull($restored->fields['cost'] ?? null);
        $this->assertArrayNotHasKey(EntryManager::SET_ASIDE_FIELD, $restored->fields);
        $this->assertEquals(1.5, EntryVersion::query()->where('entry_id', $odd)->latest('version')->firstOrFail()->fields[$price]['value']);

        $this->manager()->trash($model, $this->manager()->get($model, $whole));
        $this->assertSame([], $this->manager()->restore($model, $this->manager()->get($model, $whole)));
        $this->assertEquals(2, $this->manager()->get($model, $whole)->fields['cost']);

        // Coming back with another value is one write, and history keeps the old one.
        $before = $this->manager()->version($this->manager()->get($model, $whole));
        $this->manager()->trash($model, $this->manager()->get($model, $whole));
        $this->assertSame([], $this->manager()->restore($model, $this->manager()->get($model, $whole), instead: ['cost' => 3]));
        $back = $this->manager()->get($model, $whole);
        $this->assertEquals([3, $before + 1, false], [$back->fields['cost'], $this->manager()->version($back), $this->manager()->isTrashed($back)]);
        $this->assertEquals(2, EntryVersion::query()->where('entry_id', $whole)->latest('version')->firstOrFail()->fields[$price]['value']);
    }

    public function test_an_entry_restored_since_it_was_read_is_not_deleted()
    {
        $model = $this->registerModel('articles');
        $id = $this->manager()->create($model, ['title' => 'Hello']);
        $this->manager()->trash($model, $this->manager()->get($model, $id));
        $trashed = $this->manager()->get($model, $id);
        $this->manager()->restore($model, $trashed);

        $this->assertFalse($this->manager()->delete($model, $trashed));
        $this->assertNotNull($this->manager()->get($model, $id));

        $this->manager()->trash($model, $this->manager()->get($model, $id));
        $this->assertTrue($this->manager()->delete($model, $trashed));
        $this->assertNull($this->manager()->get($model, $id));
    }

    public function test_the_trash_field_is_filterable_and_stays_out_of_the_builder()
    {
        $model = $this->registerModel('articles');
        $this->manager()->create($model, ['title' => 'Hello']);

        $this->drain();

        $state = collect($this->stardust()->fieldStates($model->stardust_model_id))
            ->firstWhere('name', '_trashed');

        $this->assertNotNull($state);
        $this->assertTrue($state['filterable']);

        // Never written to ss_fields, so the builder never sees it.
        $this->assertSame([], ModelSchema::fromModel($model->refresh())->fields);
    }

    public function test_a_second_entry_can_be_created_once_the_trash_field_is_filterable()
    {
        $model = $this->registerModel('articles');
        $this->manager()->create($model, ['title' => 'First']);

        $this->drain();

        $entryId = $this->manager()->create($model, ['title' => 'Second']);

        $this->assertSame('Second', $this->manager()->get($model, $entryId)->fields['title']);
    }

    /**
     * The trash field's promotion defers its slot to the next tick. On
     * StarDust 0.3.0-alpha.1 any write before that tick made every later
     * tick fail on `ux_slot_assignments_field_live`, for the whole install.
     */
    public function test_a_second_write_before_the_first_tick_does_not_break_the_tick()
    {
        $created = $this->registerModel('created');
        $this->manager()->create($created, ['title' => 'First']);
        $this->manager()->create($created, ['title' => 'Second']);

        $updated = $this->registerModel('updated');
        $entryId = $this->manager()->create($updated, ['title' => 'First']);
        $this->manager()->update($updated, $entryId, ['title' => 'Changed']);

        $this->drain();

        $this->assertTrue($this->trashIndexed($created));
        $this->assertTrue($this->trashIndexed($updated));
    }

    public function test_update_preserves_the_trash_flag_it_did_not_change()
    {
        $model = $this->registerModel('articles');
        $entryId = $this->manager()->create($model, ['title' => 'Hello']);

        // Trash it directly, bypassing the manager, the way a future
        // trash() action will.
        $this->stardust()->updateEntry($model->stardust_model_id, $entryId, [
            'title' => 'Hello',
            EntryManager::TRASH_FIELD => 1,
        ]);

        $this->manager()->update($model, $entryId, ['title' => 'Changed']);

        $entry = $this->manager()->get($model, $entryId);
        $this->assertSame('Changed', $entry->fields['title']);
        $this->assertSame(1, $entry->fields[EntryManager::TRASH_FIELD]);
    }

    public function test_trash_stores_when_and_restore_clears_it()
    {
        $model = $this->registerModel('articles');
        $entryId = $this->manager()->create($model, ['title' => 'Hello']);

        $this->manager()->trash($model, $this->manager()->get($model, $entryId));

        $entry = $this->manager()->get($model, $entryId);
        $this->assertTrue($this->manager()->isTrashed($entry));
        $this->assertEqualsWithDelta(now()->getTimestamp(), $entry->fields[EntryManager::TRASH_FIELD], 5);
        $this->assertSame('Hello', $entry->fields['title']);

        // An edit made while trashed keeps the time it was trashed.
        $this->manager()->update($model, $entryId, ['title' => 'Changed']);
        $this->assertSame($entry->fields[EntryManager::TRASH_FIELD], $this->manager()->get($model, $entryId)->fields[EntryManager::TRASH_FIELD]);

        $this->manager()->restore($model, $this->manager()->get($model, $entryId));

        $restored = $this->manager()->get($model, $entryId);
        $this->assertFalse($this->manager()->isTrashed($restored));
        $this->assertSame(0, $restored->fields[EntryManager::TRASH_FIELD]);

        $this->drain();
    }

    public function test_an_authored_entry_remembers_who_made_it_and_who_saved_it_last()
    {
        $model = $this->registerModel('articles');

        $entryId = $this->manager()->create($model, ['title' => 'Hello'], 7);
        $entry = $this->manager()->get($model, $entryId);

        $this->assertSame(7, $this->manager()->createdBy($entry));
        $this->assertSame(7, $this->manager()->updatedBy($entry));
        $this->assertSame(0, $entry->fields[EntryManager::TRASH_FIELD]);

        $this->drain();
    }

    public function test_an_entry_made_without_a_user_has_no_author()
    {
        $model = $this->registerModel('articles');

        $entry = $this->manager()->get($model, $this->manager()->create($model, ['title' => 'Hello']));

        $this->assertNull($this->manager()->createdBy($entry));
        $this->assertNull($this->manager()->updatedBy($entry));
        $this->assertArrayNotHasKey(EntryManager::CREATED_BY_FIELD, $entry->fields);

        $this->drain();
    }

    public function test_the_creator_field_is_filterable_and_stays_out_of_the_builder()
    {
        $model = $this->registerModel('articles');
        $this->manager()->create($model, ['title' => 'Hello'], 7);

        $this->drain();

        $states = collect($this->stardust()->fieldStates($model->stardust_model_id));
        $this->assertTrue($states->firstWhere('name', EntryManager::CREATED_BY_FIELD)['filterable']);
        $this->assertNull($states->firstWhere('name', EntryManager::UPDATED_BY_FIELD));
        $this->assertSame([], ModelSchema::fromModel($model->refresh())->fields);
    }

    public function test_an_edit_keeps_who_made_it_and_records_who_saved_it()
    {
        $model = $this->registerModel('articles');
        $entryId = $this->manager()->create($model, ['title' => 'Hello'], 7);

        $this->manager()->update($model, $entryId, ['title' => 'Changed'], 9);

        $entry = $this->manager()->get($model, $entryId);
        $this->assertSame('Changed', $entry->fields['title']);
        $this->assertSame(7, $this->manager()->createdBy($entry));
        $this->assertSame(9, $this->manager()->updatedBy($entry));

        $this->drain();
    }

    public function test_an_edit_with_no_user_keeps_who_made_it_and_was_saved_by_nobody()
    {
        $model = $this->registerModel('articles');
        $entryId = $this->manager()->create($model, ['title' => 'Hello'], 7);
        $this->manager()->update($model, $entryId, ['title' => 'Second'], 9);

        $this->manager()->update($model, $entryId, ['title' => 'Third']);

        $entry = $this->manager()->get($model, $entryId);
        $this->assertSame(7, $this->manager()->createdBy($entry));
        $this->assertNull($this->manager()->updatedBy($entry));

        $this->drain();
    }

    public function test_editing_an_entry_that_had_no_author_does_not_give_it_one()
    {
        $model = $this->registerModel('articles');
        $entryId = $this->manager()->create($model, ['title' => 'Old']);

        $this->manager()->update($model, $entryId, ['title' => 'Changed'], 9);

        $entry = $this->manager()->get($model, $entryId);
        $this->assertNull($this->manager()->createdBy($entry));
        $this->assertSame(9, $this->manager()->updatedBy($entry));

        $this->drain();
    }

    public function test_trashing_and_restoring_keep_who_made_and_saved_it()
    {
        $model = $this->registerModel('articles');
        $entryId = $this->manager()->create($model, ['title' => 'Hello'], 7);
        $this->manager()->update($model, $entryId, ['title' => 'Changed'], 9);

        $this->manager()->trash($model, $this->manager()->get($model, $entryId));
        $trashed = $this->manager()->get($model, $entryId);
        $this->assertSame([7, 9], [$this->manager()->createdBy($trashed), $this->manager()->updatedBy($trashed)]);

        $this->manager()->restore($model, $trashed);
        $restored = $this->manager()->get($model, $entryId);
        $this->assertSame([7, 9], [$this->manager()->createdBy($restored), $this->manager()->updatedBy($restored)]);

        $this->drain();
    }

    /**
     * Two reserved fields now wait for the first tick. Writing again before
     * it must still leave the tick able to finish.
     */
    public function test_writes_before_the_first_tick_do_not_break_it_with_two_fields_waiting()
    {
        $model = $this->registerModel('articles');
        $first = $this->manager()->create($model, ['title' => 'First'], 7);
        $this->manager()->create($model, ['title' => 'Second'], 8);
        $this->manager()->update($model, $first, ['title' => 'Changed'], 9);

        $this->drain();

        $this->assertTrue($this->trashIndexed($model));
        $this->assertTrue($this->stardust()->describeModel($model->stardust_model_id)?->field(EntryManager::CREATED_BY_FIELD)?->isIndexed ?? false);
    }

    public function test_an_author_is_read_only_from_a_whole_number()
    {
        $model = $this->registerModel('articles');
        $entryId = $this->manager()->create($model, ['title' => 'Hello'], 7);
        $entry = $this->manager()->get($model, $entryId);

        $withText = new Entry($entry->id, $entry->tenantId, $entry->modelId, [EntryManager::CREATED_BY_FIELD => '12', EntryManager::UPDATED_BY_FIELD => 'abc'], $entry->createdAt, null);

        $this->assertSame(12, $this->manager()->createdBy($withText));
        $this->assertNull($this->manager()->updatedBy($withText));

        $this->drain();
    }

    public function test_get_many_reads_each_id_once()
    {
        $model = $this->registerModel('authors');
        $ada = $this->manager()->create($model, ['name' => 'Ada']);
        $grace = $this->manager()->create($model, ['name' => 'Grace']);

        $entries = $this->manager()->getMany($model, [$grace, $ada, $grace, 0, -4]);

        $this->assertSame([$grace, $ada], array_keys($entries));
        $this->assertSame('Grace', $entries[$grace]->fields['name']);
        $this->assertSame('Ada', $entries[$ada]->fields['name']);

        $this->drain();
    }

    public function test_get_many_reads_a_list_longer_than_one_call_takes()
    {
        $model = $this->registerModel('authors');
        $ada = $this->manager()->create($model, ['name' => 'Ada']);
        $grace = $this->manager()->create($model, ['name' => 'Grace']);

        $ids = [$ada, ...range(900_000, 901_099), $grace];

        $this->assertSame([$ada, $grace], array_keys($this->manager()->getMany($model, $ids)));

        $this->drain();
    }

    public function test_get_many_leaves_out_missing_and_other_models_entries()
    {
        $authors = $this->registerModel('authors');
        $posts = $this->registerModel('posts');
        $ada = $this->manager()->create($authors, ['name' => 'Ada']);
        $post = $this->manager()->create($posts, ['title' => 'Hello']);
        $gone = $this->manager()->create($authors, ['name' => 'Gone']);
        $this->manager()->trash($authors, $this->manager()->get($authors, $gone));
        $this->manager()->delete($authors, $this->manager()->get($authors, $gone));

        $entries = $this->manager()->getMany($authors, [$ada, $post, $gone, $post + 1000]);

        $this->assertSame([$ada], array_keys($entries));

        $this->drain();
    }

    public function test_get_many_leaves_out_another_sites_entries()
    {
        $ours = $this->registerModel('authors');
        $ada = $this->manager()->create($ours, ['name' => 'Ada']);

        $other = $this->makeSite(Str::lower(Str::random(12)).'.test');
        $this->asSite($other);
        $theirs = $this->registerModel('authors');
        $secret = $this->manager()->create($theirs, ['name' => 'Secret']);
        $this->assertSame([$secret], array_keys($this->manager()->getMany($theirs, [$secret])));

        $this->asSite($this->site);

        $this->assertSame([$ada], array_keys($this->manager()->getMany($ours, [$ada, $secret])));

        $this->drain();
    }

    public function test_has_entries()
    {
        $model = $this->registerModel('authors');
        $this->assertFalse($this->manager()->hasEntries($model));

        $entryId = $this->manager()->create($model, ['name' => 'Ada']);
        $this->assertTrue($this->manager()->hasEntries($model));

        $this->manager()->trash($model, $this->manager()->get($model, $entryId));
        $this->assertTrue($this->manager()->hasEntries($model), 'A trashed entry still counts.');

        $this->drain();
    }

    public function test_a_lookup_by_a_text_starts_from_the_text_and_not_from_a_flag()
    {
        $model = app(SchemaManager::class)->createModel(new ModelSchema('notes', 'Notes', fields: [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', filterable: true),
            new FieldSpec((string) Str::uuid(), 'live', 'Live', 'checkbox', filterable: true),
        ]))->model;
        $wanted = $this->manager()->create($model, ['slug' => 'wanted', 'live' => 1]);
        $this->manager()->create($model, ['slug' => 'wanted', 'live' => 0]);
        $gone = $this->manager()->create($model, ['slug' => 'wanted', 'live' => 1]);
        $this->manager()->create($model, ['slug' => 'other', 'live' => 1]);
        $this->drain();
        $this->manager()->trash($model, $this->manager()->get($model, $gone));
        $match = [LeafNode::local('slug', 'eq', 'wanted'), LeafNode::local('live', 'eq', 1)];
        $this->stardust()->engine()->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [SentStatement::class, []]);
        SentStatement::$sql = [];

        $ids = fn (bool $trashed) => array_map(fn (Entry $entry) => $entry->id, $this->manager()->page($model, trashed: $trashed, match: $match)->rows);

        $this->assertSame([$wanted], $ids(false));
        $this->assertSame([$gone], $ids(true));
        // Driven by a flag's index, the read would walk every entry that has the flag.
        $this->assertDoesNotMatchRegularExpression('/FORCE INDEX \(`\w+_i_int_/', implode("\n", SentStatement::$sql));
    }

    private function manager(): EntryManager
    {
        return app(EntryManager::class);
    }

    /**
     * Whether the model's trash field ended up indexed, the state a
     * working tick leaves it in.
     */
    private function trashIndexed(SchemaModel $model): bool
    {
        return $this->stardust()->describeModel($model->stardust_model_id)?->field(EntryManager::TRASH_FIELD)?->isIndexed ?? false;
    }
}

/**
 * Keeps the SQL a connection sends.
 */
class SentStatement extends PDOStatement
{
    /** @var list<string> */
    public static array $sql = [];

    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        self::$sql[] = $this->queryString;

        return parent::execute($params);
    }
}
