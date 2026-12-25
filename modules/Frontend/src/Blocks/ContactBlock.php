<?php

namespace Modules\Frontend\Blocks;

use App\Blocks\BlockField;
use App\Blocks\BlockType;
use Modules\Frontend\BlockRenderer;
use Modules\Frontend\PresentedBlock;

/**
 * Where on its page the contact form stands. The Website page still chooses
 * that page, and anywhere else the block shows nothing.
 */
final class ContactBlock extends BlockType implements AddsValues
{
    public const KEY = 'frontend.contact';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Contact form';
    }

    public function description(): string
    {
        return 'The form visitors write to you with, on the one page chosen for it on the Website page.';
    }

    public function icon(): string
    {
        return 'mail';
    }

    public function fields(): array
    {
        return [
            new BlockField('title', 'Heading', 'text'),
            new BlockField('text', 'Text', 'textarea', help: 'Shown above the form.'),
        ];
    }

    // It shows on one chosen page only, so AI help leaves it to the person.
    public function suggested(): bool
    {
        return false;
    }

    public function template(): string
    {
        return dirname(__DIR__, 2).'/views/blocks/frontend/contact.blade.php';
    }

    public function values(PresentedBlock $block): array
    {
        return ['form' => app(BlockRenderer::class)->form()];
    }
}
