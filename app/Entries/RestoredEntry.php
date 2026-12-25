<?php

namespace App\Entries;

/**
 * What happened to an entry on its way out of the trash.
 */
final class RestoredEntry
{
    /**
     * @param  bool  $asDraft  Whether it was published and came back as a draft.
     * @param  array<string, string>  $left  What no longer fitted and was left out, as text, by field label.
     */
    public function __construct(
        public readonly bool $asDraft,
        public readonly array $left,
    ) {}
}
