<?php

namespace App\Entries;

use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublishRule;
use StarDust\Read\Entry;

/**
 * Takes an entry out of the trash for a person or an API key. Ask EntryChecks
 * first whether it may come back at all.
 *
 * A published entry would be online again at once. For an account that may not
 * publish it comes back as a draft instead.
 */
final class EntryRestorer
{
    public function __construct(
        private readonly EntryManager $entries,
        private readonly PublishRule $publishing,
    ) {}

    /**
     * @param  int|null  $keyId  The API key doing it, for the entry's history.
     */
    public function restore(SchemaModel $model, Entry $entry, User $by, ?int $keyId = null): RestoredEntry
    {
        $box = $this->publishing->keyToUntick($model, $entry, $by);

        // Unticked in the same write, so it is never public in between.
        $left = $this->entries->restore($model, $entry, $by->id, $box === null ? [] : [$box => 0], $keyId);

        return new RestoredEntry($box !== null, $left);
    }
}
