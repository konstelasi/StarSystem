<?php

namespace Tests\Feature\Entries;

use App\Entries\VersionLimits;
use App\Entries\VersionPruner;
use App\Models\EntryVersion;
use App\Models\SchemaModel;
use App\Models\Site;
use App\Sites\CurrentSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VersionPrunerTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->site = Site::query()->findOrFail(1);
        app(CurrentSite::class)->set($this->site);
    }

    public function test_versions_go_by_when_they_were_replaced()
    {
        $model = $this->model();
        $this->version($model, 10, 1, replacedDaysAgo: 91);
        $this->version($model, 10, 2, replacedDaysAgo: 89);

        $this->assertSame(1, app(VersionPruner::class)->prune());
        $this->assertSame([2], $this->left(10));

        // 0 days keeps them for good.
        app(VersionLimits::class)->save(0, 100);
        $this->version($model, 10, 1, replacedDaysAgo: 5000);
        $this->assertSame(0, app(VersionPruner::class)->prune());
    }

    public function test_only_the_newest_of_an_entry_are_kept_and_a_run_stops_at_its_limit()
    {
        $model = $this->model();
        app(VersionLimits::class)->save(90, 2);

        foreach (range(1, 6) as $version) {
            $this->version($model, 10, $version);
        }

        $this->version($model, 11, 1);

        $this->assertSame(3, app(VersionPruner::class)->prune(3));
        $this->artisan('entries:prune-versions')->expectsOutputToContain('Removed 1 old version of entries.')->assertSuccessful();

        $this->assertSame([5, 6], $this->left(10));
        $this->assertSame([1], $this->left(11));
    }

    public function test_each_site_keeps_by_its_own_numbers()
    {
        $this->version($this->model(), 10, 1, replacedDaysAgo: 40);

        $other = Site::create(['name' => 'Other', 'domains' => ['other.test']]);
        app(CurrentSite::class)->set($other);
        app(VersionLimits::class)->save(30, 100);
        $this->version($this->model(), 20, 1, replacedDaysAgo: 40);

        app(CurrentSite::class)->set($this->site);

        $this->assertSame(1, app(VersionPruner::class)->prune());
        $this->assertSame($this->site->id, app(CurrentSite::class)->tenantId());
        $this->assertSame([10], EntryVersion::withoutGlobalScopes()->pluck('entry_id')->all());
    }

    public function test_a_number_that_makes_no_sense_reads_as_the_default()
    {
        $this->site->update(['settings' => ['entry_history' => ['days' => -1, 'count' => 'many']]]);

        $this->assertSame([90, 100], [app(VersionLimits::class)->days(), app(VersionLimits::class)->count()]);
    }

    public function test_a_deleted_model_takes_its_versions_with_it()
    {
        $model = $this->model();
        $this->version($model, 10, 1);

        $model->delete();

        $this->assertSame(0, EntryVersion::query()->count());
    }

    private function model(): SchemaModel
    {
        return SchemaModel::create(['stardust_model_id' => random_int(900_000, 999_999), 'slug' => 'articles', 'label' => 'Articles']);
    }

    private function version(SchemaModel $model, int $entryId, int $version, int $replacedDaysAgo = 0): void
    {
        EntryVersion::create([
            'model_id' => $model->id,
            'entry_id' => $entryId,
            'version' => $version,
            'fields' => [],
            'changed_fields' => [],
            'replaced_at' => now()->subDays($replacedDaysAgo),
        ]);
    }

    /**
     * @return list<int>
     */
    private function left(int $entryId): array
    {
        return EntryVersion::query()->where('entry_id', $entryId)->orderBy('version')->pluck('version')->all();
    }
}
