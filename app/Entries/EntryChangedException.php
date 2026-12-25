<?php

namespace App\Entries;

use RuntimeException;
use StarDust\Read\Entry;

/**
 * A save named a version of the entry that is no longer the latest. Nothing
 * was written. The entry as it is now comes with it, so the caller can show
 * what changed.
 */
final class EntryChangedException extends RuntimeException
{
    public function __construct(
        public readonly Entry $entry,
        public readonly int $basedOn,
        public readonly int $latest,
    ) {
        parent::__construct("Entry {$entry->id} is at version {$latest}, and this save was based on version {$basedOn}.");
    }
}
