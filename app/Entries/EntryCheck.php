<?php

namespace App\Entries;

use App\Models\SchemaModel;
use StarDust\Read\Entry;

/**
 * A rule about an entry's values that its field types can't know, asked
 * before the entry is saved or restored from the trash. Add one with
 * EntryChecks::add().
 */
interface EntryCheck
{
    /**
     * What is wrong with these values, in sentences for the admin, under the
     * form key of the field each belongs to, such as "fields.slug". Empty
     * when nothing is.
     *
     * @param  array<string, mixed>  $fields  The values to be saved, keyed by field key.
     * @param  Entry|null  $stored  The entry being saved, or null for a new one.
     * @return array<string, list<string>>
     */
    public function problems(SchemaModel $model, array $fields, ?Entry $stored): array;
}
