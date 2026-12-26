<?php

namespace Tests\Feature\Admin;

use App\Entries\EntryManager;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * Narrowing and ordering the entry list by its address. One scenario each,
 * because a StarDust test costs set-up and a drain however small.
 */
class EntryListTest extends TestCase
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

    public function test_a_longer_list_asks_no_more_than_a_short_one()
    {
        $model = $this->menu();
        $user = User::factory()->create();
        $this->dish($model, ['title' => 'Soup', 'published' => 1], $user);
        $this->drain();
        app(PublicAccess::class)->put(new PublicModel($model->id, $model->fields->firstWhere('key', 'published')->id));

        $queries = function (int $shown) use ($model, $user) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->list($user, $model, [])->assertInertia(fn (Assert $page) => $page->has('entries', $shown));
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        // The first visit also writes when the account was last seen.
        $queries(1);
        $one = $queries(1);

        foreach (['Cake', 'Tea', 'Bread'] as $title) {
            $this->dish($model, ['title' => $title], $user);
        }

        $this->assertSame($one, $queries(4));
    }

    public function test_the_address_narrows_the_list_by_fields_and_state()
    {
        $model = $this->menu();
        $user = User::factory()->create();

        $soup = $this->dish($model, ['title' => 'Soup', 'price' => 10, 'kind' => 'main', 'served' => '2026-03-01 00:00:00', 'published' => 1], $user);
        $cake = $this->dish($model, ['title' => 'Cake', 'price' => 25, 'kind' => 'sweet', 'served' => '2026-05-09 00:00:00', 'published' => 0]);
        $tea = $this->dish($model, ['title' => 'Tea', 'price' => 5, 'kind' => 'sweet']);

        // Before the first tick nothing can be filtered on, and the page says so.
        $this->list($user, $model, ['f' => ['title' => 'So']])->assertInertia(fn (Assert $page) => $page
            ->has('entries', 3)
            ->where('filters.fields.0.waiting', true)
            ->where('filters.values', []));

        $this->drain();
        app(PublicAccess::class)->put(new PublicModel($model->id, $model->fields->firstWhere('key', 'published')->id));

        $shows = fn (array $query, array $ids) => $this->list($user, $model, $query)->assertInertia(
            fn (Assert $page) => $page->where('entries', fn ($entries) => collect($entries)->pluck('id')->all() === $ids),
        );

        $shows([], [$tea, $cake, $soup]);
        $shows(['f' => ['title' => 'So']], [$soup]);
        $shows(['f' => ['price' => ['from' => '6', 'to' => '25']]], [$cake, $soup]);
        $shows(['f' => ['price' => ['to' => '9.5']]], [$tea]);
        $shows(['f' => ['kind' => 'sweet']], [$tea, $cake]);
        $shows(['f' => ['served' => ['from' => '2026-03-01', 'to' => '2026-03-01']]], [$soup]);
        $shows(['f' => ['published' => 'no']], [$tea, $cake]);
        $shows(['state' => 'published'], [$soup]);
        $shows(['state' => 'draft'], [$tea, $cake]);
        $shows(['state' => 'draft', 'f' => ['kind' => 'sweet', 'price' => ['from' => '20']]], [$cake]);
        $shows(['mine' => '1'], [$soup]);

        // What means nothing is left out, not refused.
        $shows(['f' => ['price' => ['from' => 'cheap'], 'gone' => 'x', 'title' => ['a']], 'state' => 'other'], [$tea, $cake, $soup]);

        $this->list($user, $model, ['state' => 'draft'])->assertInertia(fn (Assert $page) => $page
            ->where('filters.state', 'draft')
            ->where('filters.hasState', true));

        $this->list($user, $model, [])->assertInertia(fn (Assert $page) => $page
            ->where('entries.0.state', 'draft')
            ->where('entries.2.state', 'published'));
        $this->actingAs($user)->get($this->url('admin.models.entries.edit', ['model' => $model->id, 'entry' => $soup]))
            ->assertInertia(fn (Assert $page) => $page->where('entry.state', 'published'));

        $shows(['sort' => 'created_at'], [$soup, $cake, $tea]);
        $shows(['sort' => 'price'], [$tea, $soup, $cake]);
        $shows(['sort' => '-price'], [$cake, $soup, $tea]);
        $shows(['sort' => 'title', 'f' => ['kind' => 'sweet']], [$cake, $tea]);
        // An entry with no value is still listed.
        $shows(['sort' => '-served'], [$cake, $soup, $tea]);
        $shows(['sort' => 'gone'], [$tea, $cake, $soup]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function list(User $as, SchemaModel $model, array $query)
    {
        return $this->actingAs($as)->get($this->url('admin.models.entries.index', ['model' => $model->id, ...$query]))->assertOk();
    }

    private function menu(): SchemaModel
    {
        $field = fn (string $key, string $type, array $settings = []) => new FieldSpec((string) Str::uuid(), $key, Str::headline($key), $type, $settings, filterable: true);

        $result = app(SchemaManager::class)->createModel(new ModelSchema('dishes', 'Dishes', fields: [
            $field('title', 'text'),
            $field('price', 'number'),
            $field('kind', 'select', ['options' => ['kind' => 'static', 'options' => [['value' => 'main', 'label' => 'Main'], ['value' => 'sweet', 'label' => 'Sweet']]]]),
            $field('served', 'datetime'),
            $field('published', 'checkbox'),
        ]));

        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());

        return $result->model;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function dish(SchemaModel $model, array $fields, ?User $by = null): int
    {
        return app(EntryManager::class)->create($model, $fields, $by?->id);
    }
}
