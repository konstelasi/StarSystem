<?php

namespace App\Entries;

/**
 * A rule about an entry's values that its field types can't know, asked
 * before the entry is saved or restored from the trash. Add one with
 * EntryChecks::add().
 */
interface EntryCheck
{
    /**
     * What is wrong with these values, in sentences for the person saving,
     * under the key of the field each belongs to, such as "slug", or under an
     * empty key when it is about the whole entry. Empty when nothing is.
     *
     * @return array<string, list<string>>
     */
    public function problems(EntryToCheck $entry): array;
}
