<?php

namespace Tests\Feature\Hooks;

use App\Entries\ChecksPage;
use App\Entries\PageCheckFailed;
use App\Entries\PageChecks;
use App\Hooks\HookRegistry;
use App\Hooks\Owner;
use App\Models\SchemaModel;
use App\Modules\Manifest;
use App\Modules\SafeMode;
use Closure;
use InvalidArgumentException;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class PageChecksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // An empty registry, without what the app attaches while it boots.
        $this->app->instance(HookRegistry::class, new HookRegistry);
    }

    public function test_the_sentences_of_every_check_are_put_together()
    {
        $this->assertTrue($this->checks()->isEmpty());
        $this->assertNull($this->problems());

        $this->checks()->add('none', $this->check(fn () => null));

        $this->assertFalse($this->checks()->isEmpty());
        $this->assertNull($this->problems(), 'No check knows a page for the entry.');

        $this->checks()->add('clean', $this->check(fn () => []));
        $this->assertSame([], $this->problems());

        $this->checks()->add('one', $this->check(fn () => ['A dead link.']));
        $this->checks()->add('two', $this->check(fn () => ['Old text.']), 5);
        $this->assertSame(['Old text.', 'A dead link.'], $this->problems());
    }

    public function test_a_module_check_that_fails_is_blamed_on_its_module()
    {
        $this->mock(SafeMode::class, fn (MockInterface $mock) => $mock->shouldReceive('note')->twice()->withArgs(fn (string $slug, string $why) => $slug === 'shop' && str_starts_with($why, 'Its page check failed: ')));

        foreach ([fn () => throw new RuntimeException('Broken.'), fn () => ['slug' => 'Not a list.']] as $n => $answer) {
            $this->app->instance(HookRegistry::class, new HookRegistry);
            $this->asShop(fn () => $this->checks()->add("shop.check{$n}", $this->check($answer)));

            try {
                $this->problems();
                $this->fail('A check that fails says nothing about the page.');
            } catch (PageCheckFailed) {
            }
        }
    }

    public function test_a_module_has_to_list_the_point_and_give_a_check()
    {
        foreach ([
            'page_check, which its module.json' => fn () => app(HookRegistry::class)->asOwner(new Owner('shop', 'Shop', []), fn () => $this->checks()->add('shop.check', $this->check(fn () => null))),
            "isn't a class that implements" => fn () => $this->checks()->add('core', self::class),
        ] as $says => $add) {
            try {
                $add();
                $this->fail('It should have been refused.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($says, $e->getMessage());
            }
        }
    }

    private function asShop(Closure $callback): void
    {
        app(HookRegistry::class)->asOwner(new Owner('shop', 'Shop', Manifest::POINTS), $callback);
    }

    private function checks(): PageChecks
    {
        return $this->app->make(PageChecks::class);
    }

    /**
     * @return list<string>|null
     */
    private function problems(): ?array
    {
        return $this->checks()->problems(new SchemaModel, 1);
    }

    private function check(Closure $answer): ChecksPage
    {
        return new class($answer) implements ChecksPage
        {
            public function __construct(private readonly Closure $answer) {}

            public function problems(SchemaModel $model, int $entryId): ?array
            {
                return ($this->answer)();
            }
        };
    }
}
