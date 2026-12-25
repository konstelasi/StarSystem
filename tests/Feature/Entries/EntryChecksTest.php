<?php

namespace Tests\Feature\Entries;

use App\Entries\EntryCheck;
use App\Entries\EntryChecks;
use App\Entries\EntryToCheck;
use App\Hooks\HookRegistry;
use App\Hooks\Owner;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\Modules\Manifest;
use App\Modules\SafeMode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Mockery\MockInterface;
use RuntimeException;
use StarDust\Read\Entry;
use stdClass;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

class EntryChecksTest extends TestCase
{
    use CrossSite;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // An empty registry, without the checks the app adds while it boots.
        $this->app->instance(HookRegistry::class, new HookRegistry($this->app));
    }

    public function test_nothing_is_wrong_when_nobody_checks()
    {
        $this->assertSame([], $this->problems());
    }

    public function test_the_answers_of_every_check_are_put_together_by_field()
    {
        $this->checks()->add('late', $this->answering(['slug' => ['Taken.'], 'title' => ['Too long.']]), 20);
        $this->checks()->add('early', $this->answering(['slug' => ['Bad shape.']]));

        $this->assertSame(['slug' => ['Bad shape.', 'Taken.'], 'title' => ['Too long.']], $this->problems());
    }

    public function test_a_check_is_handed_the_values_of_the_models_own_fields()
    {
        $seen = [];
        $this->checks()->add('look', $this->check(function (EntryToCheck $entry) use (&$seen) {
            $seen[] = [$entry->fields, $entry->entryId, $entry->stored, $entry->by];

            return [];
        }));
        $stored = new Entry(41, 1, 1, ['title' => 'Old', '_trashed' => 0, 'gone' => 'x'], CarbonImmutable::now(), null);
        $this->asSite($this->defaultSite());
        $user = User::factory()->create();

        $this->checks()->problems($this->model(), ['title' => 'New', '_created_by' => 7], null, null);
        $this->checks()->problems($this->model(), ['title' => 'New'], $stored, $user);

        $this->assertSame([
            [['title' => 'New'], null, null, null],
            [['title' => 'New'], 41, ['title' => 'Old'], $user->id],
        ], $seen);
    }

    public function test_a_sentence_about_no_field_lands_on_the_whole_entry()
    {
        $this->checks()->add('shop', $this->answering(['price' => ['Too low.'], '' => ['Closed today.']]));

        $this->assertSame(['' => ['Too low.', 'Closed today.']], $this->problems());
        $this->assertSame(['form' => ['Too low.'], 'fields.slug' => ['Taken.']], EntryChecks::formErrors(['' => ['Too low.'], 'slug' => ['Taken.']]));
    }

    public function test_a_module_check_that_fails_refuses_the_save_and_the_rest_still_speak()
    {
        $this->mock(SafeMode::class, fn (MockInterface $mock) => $mock->shouldReceive('note')->twice()->withArgs(fn (string $slug, string $why) => $slug === 'shop' && str_starts_with($why, 'Its entry check failed: ')));

        $this->asShop(function () {
            $this->checks()->add('shop.throws', $this->check(fn () => throw new RuntimeException('Broken.')));
            $this->checks()->add('shop.shape', $this->check(fn () => ['slug' => 'Not a list.']));
        });
        $this->checks()->add('core', $this->answering(['slug' => ['Taken.']]));

        $sentence = 'The module Shop could not check this, so nothing was saved.';
        $this->assertSame(['' => [$sentence, $sentence], 'slug' => ['Taken.']], $this->problems());
    }

    public function test_what_starsystems_own_check_throws_is_let_through()
    {
        $this->checks()->add('core', $this->check(fn () => throw new RuntimeException('Broken.')));

        $this->expectException(RuntimeException::class);

        $this->problems();
    }

    public function test_a_check_can_be_added_by_its_class_and_is_built_when_it_is_needed()
    {
        $class = $this->answering(['title' => ['Wrong.']])::class;
        $this->app->bind($class, fn () => $this->answering(['title' => ['Built.']]));

        $this->checks()->add('shop.stock', $class);

        $this->assertSame(['title' => ['Built.']], $this->problems());
    }

    public function test_a_module_that_fails_loses_its_checks()
    {
        $this->asShop(fn () => $this->checks()->add('shop.stock', $this->answering(['title' => ['Wrong.']])));
        $this->assertNotSame([], $this->problems());

        app(HookRegistry::class)->removeOwnedBy('shop');

        $this->assertSame([], $this->problems());
    }

    public function test_a_class_that_is_not_a_check_or_does_not_exist_is_refused_when_it_is_added()
    {
        foreach ([new stdClass, stdClass::class, 'Modules\\Shop\\StokCheck'] as $wrong) {
            try {
                $this->checks()->add('shop.stock', $wrong);
                $this->fail('It should have been refused.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('[shop.stock]', $e->getMessage());
            }
        }

        $this->assertSame([], $this->problems());
    }

    private function asShop(Closure $callback): void
    {
        app(HookRegistry::class)->asOwner(new Owner('shop', 'Shop', Manifest::POINTS), $callback);
    }

    private function checks(): EntryChecks
    {
        return $this->app->make(EntryChecks::class);
    }

    private function model(): SchemaModel
    {
        return (new SchemaModel)->setRelation('fields', collect([
            new SchemaField(['key' => 'title']),
            new SchemaField(['key' => 'slug']),
        ]));
    }

    /**
     * @return array<string, list<string>>
     */
    private function problems(): array
    {
        return $this->checks()->problems($this->model(), [], null, null);
    }

    /**
     * @param  array<string, list<string>>  $answer
     */
    private function answering(array $answer): EntryCheck
    {
        return $this->check(fn () => $answer);
    }

    private function check(Closure $answer): EntryCheck
    {
        return new class($answer) implements EntryCheck
        {
            public function __construct(private readonly ?Closure $answer = null) {}

            public function problems(EntryToCheck $entry): array
            {
                return ($this->answer)($entry);
            }
        };
    }
}
