<?php

namespace App\Entries;

use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublishRule;
use Illuminate\Support\Arr;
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
     * @return bool Whether it was published and came back as a draft.
     */
    public function restore(SchemaModel $model, Entry $entry, User $by, ?int $keyId = null): bool
    {
        $box = $this->publishing->keyToUntick($model, $entry, $by);

        if ($box !== null) {
            // Unticked while still in the trash, so it is never public in between.
            $fields = Arr::only($entry->fields, $model->fields->pluck('key')->all());
            $this->entries->update($model, $entry->id, [...$fields, $box => 0], $by->id, keyId: $keyId);
            $entry = $this->entries->get($model, $entry->id) ?? $entry;
        }

        $this->entries->restore($model, $entry, $by->id);

        return $box !== null;
    }
}
