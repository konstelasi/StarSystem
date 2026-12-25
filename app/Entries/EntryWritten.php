<?php

namespace App\Entries;

use App\Hooks\Hook;
use App\Models\SchemaModel;
use App\Models\Site;
use Throwable;

/**
 * An entry was written, announced once StarDust has stored the change. It
 * names the entry and carries no values, so a listener that wants them reads
 * them with EntryManager::get() and never holds old ones. A deleted entry can
 * no longer be read.
 *
 * Listen from a module's provider:
 *
 *     EntryWritten::listen(function (EntryWritten $event, ?Site $site) {
 *         if ($event->change === EntryChange::Created) { ... }
 *     });
 */
final class EntryWritten
{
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
     * Calls $listener after every write. The entry is already stored by then,
     * so what a listener throws is reported and the other listeners still run.
     *
     * @param  callable(self, Site|null): mixed  $listener
     */
    public static function listen(callable $listener, int $priority = 10): void
    {
        Hook::addAction(self::class, function (self $event, ?Site $site) use ($listener) {
            try {
                $listener($event, $site);
            } catch (Throwable $e) {
                report($e);
            }
        }, $priority);
    }
}
