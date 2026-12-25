<?php

namespace App\Slots;

use App\Hooks\HookRegistry;
use InvalidArgumentException;

/**
 * A place on an admin page where modules show a part of their own. Each place
 * is a subclass, whose properties say what the page is about. A module adds a
 * part from its provider:
 *
 *     DashboardSlot::add('shop.sales', SalesPart::class);
 */
abstract class Slot
{
    /**
     * Lower numbers show first.
     *
     * @param  SlotPart|class-string<SlotPart>  $part
     *
     * @throws InvalidArgumentException
     */
    public static function add(string $key, SlotPart|string $part, int $order = 10): void
    {
        $hooks = app(HookRegistry::class);
        $hooks->requirePoint('view_slot');

        if ($hooks->owner() === null) {
            throw new InvalidArgumentException("[{$key}] can't be added. A part's script comes from a module's assets, so only a module can add one.");
        }

        if (! is_a($part, SlotPart::class, true)) {
            $given = is_object($part) ? $part::class : $part;

            throw new InvalidArgumentException("[{$key}] can't be added, because {$given} isn't a class that implements ".SlotPart::class.'.');
        }

        $hooks->extend(static::class, $key, $part, $order);
    }
}
