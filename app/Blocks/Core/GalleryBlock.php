<?php

namespace App\Blocks\Core;

use App\Blocks\BlockField;
use App\Blocks\BlockType;

final class GalleryBlock extends BlockType
{
    public function key(): string
    {
        return 'gallery';
    }

    public function label(): string
    {
        return 'Gallery';
    }

    public function description(): string
    {
        return 'Several pictures side by side.';
    }

    public function icon(): string
    {
        return 'images';
    }

    public function fields(): array
    {
        return [
            new BlockField('pictures', 'Pictures', 'file', required: true, settings: ['multiple' => true, 'accept' => ['image/*']]),
            new BlockField('caption', 'Caption', 'text'),
        ];
    }
}
