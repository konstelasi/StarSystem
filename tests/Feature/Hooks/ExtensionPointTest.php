<?php

namespace Tests\Feature\Hooks;

use App\Entries\EntryCheck;
use App\Entries\EntryChecks;
use App\Hooks\Added;
use App\Hooks\HookRegistry;
use App\Hooks\Owner;
use App\Models\SchemaModel;
use InvalidArgumentException;
use StarDust\Read\Entry;
use Tests\TestCase;

class ExtensionPointTest extends TestCase
{
    private HookRegistry $hooks;

    protected function setUp(): void
    {
        parent::setUp();

        // An empty registry, without what the app attaches while it boots.
        $this->hooks = new HookRegistry($this->app);
        $this->app->instance(HookRegistry::class, $this->hooks);
    }

    public function test_attached_classes_run_by_number_and_then_as_added()
    {
        $this->attach('late', 20);
        $this->attach('first');
        $this->attach('second');

        $this->assertSame(['first', 'second', 'late'], $this->keys());
    }

    public function test_a_key_can_be_taken_only_once()
    {
        $this->asModule(['entry_check'], fn () => $this->attach('shop.stock'));

        $this->assertRefused('[shop.stock] is already taken by Shop.', fn () => $this->attach('shop.stock'));

        $this->attach('core');
        $this->assertRefused('[core] is already taken by StarSystem.', fn () => $this->attach('core'));
    }

    public function test_a_module_starts_its_keys_with_its_slug()
    {
        $this->assertRefused('[stock] must start with "shop.", as in "shop.check".', fn () => $this->asModule(['entry_check'], fn () => $this->attach('stock')));

        $this->assertSame([], $this->keys());
    }

    public function test_a_module_attaches_only_where_its_manifest_says()
    {
        $this->assertRefused('Shop attaches to entry_check, which its module.json doesn\'t list under "points".', fn () => $this->asModule([], fn () => $this->attach('shop.stock')));

        $this->assertRefused('There is no extension point [entry_saved].', fn () => $this->hooks->requirePoint('entry_saved'));
    }

    /**
     * @param  list<string>  $points
     */
    private function asModule(array $points, callable $callback): void
    {
        $this->hooks->asOwner(new Owner('shop', 'Shop', $points), $callback);
    }

    private function assertRefused(string $message, callable $callback): void
    {
        try {
            $callback();
            $this->fail('It should have been refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    private function attach(string $key, int $order = 10): void
    {
        $this->app->make(EntryChecks::class)->add($key, new class implements EntryCheck
        {
            public function problems(SchemaModel $model, array $fields, ?Entry $stored): array
            {
                return [];
            }
        }, $order);
    }

    /**
     * @return list<string>
     */
    private function keys(): array
    {
        return array_map(fn (Added $added) => $added->key, $this->hooks->extensions(EntryChecks::class));
    }
}
