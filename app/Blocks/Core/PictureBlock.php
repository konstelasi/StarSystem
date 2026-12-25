<?php

namespace App\Blocks\Core;

use App\Blocks\BlockField;
use App\Blocks\BlockType;

final class PictureBlock extends BlockType
{
    public function key(): string
    {
        return 'picture';
    }

    public function label(): string
    {
        return 'Picture';
    }

    public function description(): string
    {
        return 'One picture with a line of text under it.';
    }

    public function icon(): string
    {
        return 'image';
    }

    public function fields(): array
    {
        return [
            new BlockField('picture', 'Picture', 'file', required: true, settings: ['accept' => ['image/*']]),
            new BlockField('caption', 'Caption', 'text'),
        ];
    }
}
