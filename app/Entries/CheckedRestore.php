<?php

namespace App\Entries;

use App\Models\SchemaModel;
use App\Models\User;
use App\Schema\SchemaManager;
use Illuminate\Contracts\Cache\LockTimeoutException;

/**
 * Takes one trashed entry back out for a person, after the entry checks,
 * whether it was asked for alone or as one of several.
 */
final class CheckedRestore
{
    public function __construct(
        private readonly EntryManager $entries,
        private readonly EntryChecks $checks,
        private readonly CheckedWrites $writes,
        private readonly EntryRestorer $restorer,
        private readonly SchemaManager $schema,
    ) {}

    /**
     * @return RestoredEntry|string|null Why it may not come back, or null when the entry is gone.
     *
     * @throws LockTimeoutException when somebody else keeps the entry or its model.
     */
    public function restore(SchemaModel $model, int $entryId, User $by): RestoredEntry|string|null
    {
        return $this->writes->run($model, function () use ($model, $entryId, $by) {
            $current = $this->entries->get($model, $entryId);

            if ($current === null) {
                return null;
            }

            // A published box under its new name reads as unticked, so an
            // account that may not publish would put the entry back online.
            if ($this->schema->outOfStep($model)) {
                return "The last change to this model didn't finish. Open the model builder and finish it, then try again.";
            }

            // Something may have changed while it was away, such as its
            // address being given to another entry.
            $problems = $this->checks->problems($model, $this->entries->withSetAside($model, $current->fields), $current, $by);

            if ($problems !== []) {
                return array_values($problems)[0][0];
            }

            try {
                return $this->restorer->restore($model, $current, $by);
            } catch (EntryChangedException) {
                return 'Somebody else changed this entry just now. Try again.';
            }
        });
    }
}
