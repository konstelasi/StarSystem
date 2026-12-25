<?php

namespace Tests\Feature\Entries;

use App\Entries\EntryChangedException;
use App\Entries\EntryManager;
use App\Entries\EntryVersions;
use App\Models\EntryVersion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * Whole scenarios, because a StarDust test costs set-up however small.
 */
class EntryVersionsTest extends TestCase
{
    use ManagesTestModels, RefreshDatabase, UsesStarDust;

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_every_save_that_changes_something_keeps_what_was_there()
    {
        $model = $this->create('articles', 'Articles');
        [$title, $body] = $model->fields->pluck('id')->all();
        $entries = $this->entries();

        CarbonImmutable::setTestNow('2026-12-01 10:00:00');
        $id = $entries->create($model, ['title' => 'One', 'body' => 'Text'], 7);
        $this->assertSame(1, $entries->version($entries->get($model, $id)));
        $this->assertSame(0, EntryVersion::query()->count());

        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
        $this->assertSame(2, $entries->update($model, $id, ['title' => 'Two', 'body' => 'Text'], 8));

        // The same values again make no version, and don't change who saved it.
        $this->assertSame(2, $entries->update($model, $id, ['title' => 'Two', 'body' => 'Text'], 9));
        $this->assertSame(8, $entries->updatedBy($entries->get($model, $id)));

        // By an API key, and then by StarSystem itself.
        $this->assertSame(3, $entries->update($model, $id, ['title' => 'Three'], keyId: 4));
        $this->assertSame(4, $entries->updatedByKey($entries->get($model, $id)));
        $this->assertSame(4, $entries->update($model, $id, ['title' => 'Four']));

        $versions = EntryVersion::query()->orderBy('version')->get();
        $this->assertSame([[1, 7, null], [2, 8, null], [3, null, 4]], $versions->map(fn (EntryVersion $row) => [$row->version, $row->user_id, $row->key_id])->all());
        $this->assertEquals(['label' => 'Title', 'type' => 'text', 'value' => 'One'], $versions[0]->fields[$title]);
        $this->assertSame([$title => 'Title'], $versions[0]->changed_fields);
        $this->assertEqualsCanonicalizing([$title, $body], array_keys($versions[1]->changed_fields));
        $this->assertSame('2026-12-01 10:00:00', $versions[0]->saved_at?->toDateTimeString());
        $this->assertSame('2026-12-02 10:00:00', $versions[0]->replaced_at->toDateTimeString());

        // The trash is not a version, and deleting for good takes them all.
        $entries->trash($model, $entries->get($model, $id));
        $entries->restore($model, $entries->get($model, $id));
        $this->assertSame(4, $entries->version($entries->get($model, $id)));
        $this->assertSame(3, EntryVersion::query()->count());

        $entries->trash($model, $entries->get($model, $id));
        $entries->delete($model, $entries->get($model, $id));
        $this->assertSame(0, EntryVersion::query()->count());
    }

    public function test_a_save_on_an_older_version_is_refused_and_writes_nothing()
    {
        $model = $this->create('articles', 'Articles');
        $entries = $this->entries();

        // Written before versions existed, so it has no number.
        $id = $this->writeEntry($model->stardust_model_id, ['title' => 'Old']);
        $this->assertSame(1, $entries->version($entries->get($model, $id)));

        // What a save that broke off after keeping the copy leaves behind.
        app(EntryVersions::class)->keep($model, $id, 1, ['title' => 'Old'], ['body'], 3, null, null);

        $this->assertSame(2, $entries->update($model, $id, ['title' => 'By Rina'], 7, basedOn: 1));
        $kept = EntryVersion::query()->sole();
        $this->assertNull($kept->user_id);
        $this->assertNull($kept->saved_at);
        $this->assertSame(['Title'], array_values($kept->changed_fields));

        try {
            $entries->update($model, $id, ['title' => 'By Sam'], 8, basedOn: 1);
            $this->fail('The older version was accepted.');
        } catch (EntryChangedException $e) {
            $this->assertSame([1, 2], [$e->basedOn, $e->latest]);
            $this->assertSame('By Rina', $e->entry->fields['title']);
        }

        $this->assertSame('By Rina', $entries->get($model, $id)->fields['title']);
        $this->assertSame(1, EntryVersion::query()->count());

        // A caller that names no version is let through.
        $this->assertSame(3, $entries->update($model, $id, ['title' => 'By a program']));

        // The purge and a list read an entry earlier than they write it.
        $stale = $entries->get($model, $id);
        $entries->update($model, $id, ['title' => 'Later']);
        $entries->trash($model, $stale);
        $this->assertSame('Later', $entries->get($model, $id)->fields['title']);
    }

    private function entries(): EntryManager
    {
        return app(EntryManager::class);
    }
}
