<?php

namespace App\Blocks;

use App\Api\Content\ValueForms;
use App\Models\SchemaField;

/**
 * The files a stored value names, whether the field holds them itself or has
 * them inside its blocks.
 */
final class FieldFiles
{
    /**
     * @return list<string> Lower case uuids.
     */
    public static function ids(SchemaField $field, mixed $stored): array
    {
        return match ($field->type) {
            'file' => ValueForms::fileIds($stored),
            'blocks' => app(BlockList::class)->fileIds($stored),
            default => [],
        };
    }
}
