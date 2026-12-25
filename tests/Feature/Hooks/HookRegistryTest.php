<?php

namespace Tests\Feature\Hooks;

use App\Hooks\HookRegistry;
use App\Hooks\Owner;
use stdClass;
use Tests\TestCase;

class HookRegistryTest extends TestCase
{
    public function test_what_one_module_added_can_be_dropped_together()
    {
        $hooks = new HookRegistry;
        $hooks->extend('point', 'core', new stdClass);
        $hooks->asOwner(new Owner('broken', 'Broken'), function () use ($hooks) {
            $hooks->extend('point', 'broken.one', new stdClass);
            $hooks->extend('other', 'broken.two', new stdClass);
        });

        $hooks->removeOwnedBy('broken');

        $this->assertSame(['core'], array_column($hooks->extensions('point'), 'key'));
        $this->assertSame([], $hooks->extensions('other'));
        $this->assertNull($hooks->owner());
    }
}
