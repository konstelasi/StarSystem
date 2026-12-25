<?php

namespace Modules\Frontend;

use App\Entries\ChecksPage;
use App\Entries\EntryManager;
use App\Models\SchemaModel;

/**
 * The same findings the form of an entry shows, for whoever asks by the
 * entry's id, such as a connected AI app. It also hears when some links
 * weren't followed.
 */
final class PageCheckForApps implements ChecksPage
{
    public function __construct(
        private readonly DraftPage $pages,
        private readonly EntryManager $entries,
        private readonly PageCheck $check,
    ) {}

    /**
     * @return list<string>|null
     */
    public function problems(SchemaModel $model, int $entryId): ?array
    {
        $entry = $this->entries->get($model, $entryId);
        $match = $entry === null || $this->entries->isTrashed($entry) ? null : $this->pages->match($model, $entry);

        return $match === null ? null : $this->check->problems($match, sayWhenCut: true);
    }
}
