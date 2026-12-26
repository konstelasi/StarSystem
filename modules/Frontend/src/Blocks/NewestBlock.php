<?php

namespace Modules\Frontend\Blocks;

use App\Blocks\BlockField;
use App\Blocks\BlockType;
use Modules\Frontend\PresentedBlock;

/**
 * Links to the newest published entries of one of the site's lists. The list
 * is named by its address, since the choices of a dropdown in a block type are
 * fixed in code.
 */
final class NewestBlock extends BlockType implements AddsValues
{
    public const KEY = 'frontend.newest';

    private const COUNT = 3;

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Entries from a list';
    }

    public function description(): string
    {
        return 'Shows the first entries of a list, such as your latest news.';
    }

    public function icon(): string
    {
        return 'newspaper';
    }

    public function fields(): array
    {
        return [
            new BlockField('title', 'Heading', 'text'),
            new BlockField('list', 'Which list', 'text', required: true, help: 'The address of the list, such as news. The entries come in the order of that list.'),
            new BlockField('count', 'How many', 'number', settings: ['whole' => true, 'min' => 1, 'max' => NewestEntries::MOST], help: 'From 1 to '.NewestEntries::MOST.'. Left empty, it shows '.self::COUNT.'.'),
        ];
    }

    // Its list is an address to look up, which AI help would make up.
    public function suggested(): bool
    {
        return false;
    }

    public function template(): string
    {
        return dirname(__DIR__, 2).'/views/blocks/newest.blade.php';
    }

    public function values(PresentedBlock $block): array
    {
        return ['entries' => app(NewestEntries::class)->of($block->text('list'), self::count($block))];
    }

    public static function count(PresentedBlock $block): int
    {
        $count = (int) $block->text('count');

        return $count < 1 ? self::COUNT : min($count, NewestEntries::MOST);
    }
}
