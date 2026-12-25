<?php

namespace Modules\Example;

use App\Entries\EntryCheck;
use App\Entries\EntryToCheck;

class TitleCheck implements EntryCheck
{
    public function problems(EntryToCheck $entry): array
    {
        return ($entry->fields['title'] ?? null) === 'Refused by the example' ? ['title' => ['Give it a real title.']] : [];
    }
}
