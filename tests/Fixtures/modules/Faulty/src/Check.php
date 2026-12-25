<?php

namespace Modules\Faulty;

use App\Entries\EntryCheck;
use App\Entries\EntryToCheck;

class Check implements EntryCheck
{
    public function problems(EntryToCheck $entry): array
    {
        return [];
    }
}
