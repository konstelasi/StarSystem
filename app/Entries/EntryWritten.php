<?php

namespace App\Entries;

use App\Hooks\HookRegistry;
use App\Models\SchemaModel;
use Closure;
use InvalidArgumentException;

/**
 * An entry was written, announced once StarDust has stored the change. It
 * names the entry and carries no values, so a listener that wants them reads
 * them with EntryManager::get() and never holds old ones. A deleted entry can
 * no longer be read.
 *
 * Listen from a module's provider, with "entry_written" under "points" in its
 * module.json:
 *
 *     EntryWritten::listen(function (EntryWritten $event) {
 *         if ($event->change === EntryChange::Created) { ... }
 *     });
 *
 * The entry's site is $event->model->tenant_id.
 */
final class EntryWritten
{
    /** Numbers each listener's key, since listeners have no name of their own. */
    private static int $listeners = 0;

    /**
     * @param  int|null  $by  The user id of whoever did it, or null when no account did, such as the trash purge.
     */
    public function __construct(
        public readonly SchemaModel $model,
        public readonly int $entryId,
        public readonly EntryChange $change,
        public readonly ?int $by = null,
    ) {}

    /**
     * Calls $listener after every write. Lower numbers run first. The entry is
     * already stored by then, so what a listener throws is noted and the
     * other listeners still run.
     *
     * @param  callable(self): mixed  $listener
     *
     * @throws InvalidArgumentException when a module's module.json doesn't list "entry_written"
     */
    public static function listen(callable $listener, int $order = 10): void
    {
        $hooks = app(HookRegistry::class);
        $hooks->requirePoint('entry_written');

        $owner = $hooks->owner()->slug ?? 'core';
        $hooks->extend(self::class, $owner.'.listener_'.++self::$listeners, Closure::fromCallable($listener), $order);
    }
}
