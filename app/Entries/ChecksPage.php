<?php

namespace App\Entries;

use App\Models\SchemaModel;

/**
 * Finds what a visitor would trip over on the page of a saved entry. StarSystem
 * has no pages of its own, so a module that draws them answers. Add one with
 * PageChecks::add().
 */
interface ChecksPage
{
    /**
     * What is wrong on the entry's page, in sentences for a person. An empty
     * list when nothing is, and null when the entry has no page of its own.
     *
     * Whoever asks has already made sure that the caller may read this entry.
     *
     * @return list<string>|null
     */
    public function problems(SchemaModel $model, int $entryId): ?array;
}
