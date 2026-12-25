<?php

namespace Tests\Feature\Entries;

use App\Entries\EntryCheck;
use App\Entries\EntryChecks;
use App\Hooks\HookRegistry;
use App\Hooks\Owner;
use App\Models\SchemaModel;
use App\Modules\Manifest;
use InvalidArgumentException;
use StarDust\Read\Entry;
use stdClass;
use Tests\TestCase;

class EntryChecksTest extends TestCase
{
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
        $this->checks()->add('late', $this->check(['fields.slug' => ['Taken.'], 'fields.title' => ['Too long.']]), 20);
        $this->checks()->add('early', $this->check(['fields.slug' => ['Bad shape.']]));

        $this->assertSame(['fields.slug' => ['Bad shape.', 'Taken.'], 'fields.title' => ['Too long.']], $this->problems());
    }

    public function test_a_check_can_be_added_by_its_class_and_is_built_when_it_is_needed()
    {
        $class = $this->check(['fields.a' => ['Wrong.']])::class;
        $this->app->bind($class, fn () => $this->check(['fields.a' => ['Built.']]));

        $this->checks()->add('shop.stock', $class);

        $this->assertSame(['fields.a' => ['Built.']], $this->problems());
    }

    public function test_a_module_that_fails_loses_its_checks()
    {
        $hooks = app(HookRegistry::class);
        $hooks->asOwner(new Owner('shop', 'Shop', Manifest::POINTS), fn () => $this->checks()->add('shop.stock', $this->check(['fields.a' => ['Wrong.']])));
        $this->assertNotSame([], $this->problems());

        $hooks->removeOwnedBy('shop');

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

    private function checks(): EntryChecks
    {
        return $this->app->make(EntryChecks::class);
    }

    /**
     * @return array<string, list<string>>
     */
    private function problems(): array
    {
        return $this->checks()->problems(new SchemaModel, [], null);
    }

    /**
     * @param  array<string, list<string>>  $answer
     */
    private function check(array $answer): EntryCheck
    {
        return new class($answer) implements EntryCheck
        {
            /**
             * @param  array<string, list<string>>  $answer
             */
            public function __construct(private readonly array $answer = []) {}

            public function problems(SchemaModel $model, array $fields, ?Entry $stored): array
            {
                return $this->answer;
            }
        };
    }
}
