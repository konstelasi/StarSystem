<?php

namespace App\Blocks\Core;

use App\Blocks\BlockField;
use App\Blocks\BlockType;

final class TextBlock extends BlockType
{
    public function key(): string
    {
        return 'text';
    }

    public function label(): string
    {
        return 'Text';
    }

    public function description(): string
    {
        return 'Text with headings, lists and links.';
    }

    public function icon(): string
    {
        return 'pilcrow';
    }

    public function fields(): array
    {
        return [new BlockField('body', 'Text', 'rich_text', required: true)];
    }
}
