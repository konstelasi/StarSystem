<?php

namespace App\Blocks\Core;

use App\Blocks\BlockField;
use App\Blocks\BlockType;

final class HeroBlock extends BlockType
{
    public function key(): string
    {
        return 'hero';
    }

    public function label(): string
    {
        return 'Hero';
    }

    public function description(): string
    {
        return 'A large title with a picture and a button, for the top of a page.';
    }

    public function icon(): string
    {
        return 'panel-top';
    }

    public function fields(): array
    {
        return [
            new BlockField('title', 'Title', 'text', required: true),
            new BlockField('text', 'Text', 'textarea'),
            new BlockField('picture', 'Picture', 'file', settings: ['accept' => ['image/*']]),
            new BlockField('button_text', 'Words on the button', 'text', help: 'The button shows once it has words and an address.'),
            new BlockField('button_link', 'Where the button leads', 'url', settings: ['own_site' => true], help: 'A page of this website such as /contact, a full address, or a link that calls or writes, such as tel:+62274123456 or mailto:hello@example.com.', linkText: 'button_text'),
        ];
    }
}
