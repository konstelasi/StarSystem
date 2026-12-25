<?php

namespace App\Blocks\Core;

use App\Blocks\BlockField;
use App\Blocks\BlockType;

final class QuoteBlock extends BlockType
{
    public function key(): string
    {
        return 'quote';
    }

    public function label(): string
    {
        return 'Quote';
    }

    public function description(): string
    {
        return 'What someone said, with their name.';
    }

    public function icon(): string
    {
        return 'quote';
    }

    public function fields(): array
    {
        return [
            new BlockField('text', 'What was said', 'textarea', required: true),
            new BlockField('name', 'Who said it', 'text'),
            new BlockField('about', 'What they do', 'text'),
        ];
    }
}
