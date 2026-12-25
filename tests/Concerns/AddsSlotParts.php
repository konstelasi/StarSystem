<?php

namespace Tests\Concerns;

use App\Hooks\HookRegistry;
use App\Hooks\Owner;
use App\Models\User;
use App\Slots\Slot;
use App\Slots\SlotPart;
use Closure;

/**
 * Adds parts to slots as the loaded Example module.
 */
trait AddsSlotParts
{
    /**
     * @param  class-string<Slot>  $slot
     * @param  Closure(Slot, User): (array<string, mixed>|null)  $props
     */
    private function addPart(string $slot, string $name, Closure $props, int $order = 10): void
    {
        $part = new class($name, $props) implements SlotPart
        {
            public function __construct(private readonly string $name, private readonly Closure $props) {}

            public function script(): string
            {
                return 'components.js';
            }

            public function component(): string
            {
                return $this->name;
            }

            public function props(Slot $slot, User $user): ?array
            {
                return ($this->props)($slot, $user);
            }
        };

        app(HookRegistry::class)->asOwner(
            new Owner('example', 'Example', ['view_slot']),
            fn () => $slot::add('example.'.strtolower($name), $part, $order),
        );
    }
}
