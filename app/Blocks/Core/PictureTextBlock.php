<?php

namespace App\Blocks\Core;

use App\Blocks\BlockField;
use App\Blocks\BlockType;
use App\Schema\OptionsSource;

final class PictureTextBlock extends BlockType
{
    public function key(): string
    {
        return 'picture_text';
    }

    public function label(): string
    {
        return 'Picture with text';
    }

    public function description(): string
    {
        return 'A picture on one side and text on the other.';
    }

    public function icon(): string
    {
        return 'panel-left';
    }

    public function fields(): array
    {
        return [
            new BlockField('picture', 'Picture', 'file', required: true, settings: ['accept' => ['image/*']]),
            new BlockField('title', 'Title', 'text'),
            new BlockField('text', 'Text', 'rich_text', required: true),
            // Without a choice it is the left.
            new BlockField('side', 'The picture stands on the', 'select', settings: ['options' => OptionsSource::static([
                ['value' => 'left', 'label' => 'left'],
                ['value' => 'right', 'label' => 'right'],
            ])], help: 'On a phone the picture is always above the text.'),
        ];
    }
}
