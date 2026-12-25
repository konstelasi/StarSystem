<?php

namespace App\Entries;

/**
 * What a write did to an entry.
 */
enum EntryChange: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Trashed = 'trashed';
    case Restored = 'restored';
    case Deleted = 'deleted';
}
