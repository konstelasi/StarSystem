<?php

namespace App\Entries;

use App\Hooks\ExtensionPoint;
use App\Models\SchemaModel;
use StarDust\Read\Entry;

/**
 * Every check an entry has to pass. Code that saves an entry for a person asks
 * this first, as EntryController does.
 *
 * @extends ExtensionPoint<EntryCheck>
 */
final class EntryChecks extends ExtensionPoint
{
    protected function type(): string
    {
        return EntryCheck::class;
    }

    protected function point(): string
    {
        return 'entry_check';
    }

    /**
     * What every check has to say, with the messages for one field together.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, list<string>>
     */
    public function problems(SchemaModel $model, array $fields, ?Entry $stored): array
    {
        $problems = [];

        foreach ($this->added() as $added) {
            $check = $this->build($added);
            $problems = array_merge_recursive($problems, $check->problems($model, $fields, $stored));
        }

        return $problems;
    }
}
