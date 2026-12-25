<?php

namespace Modules\Frontend\Blocks;

use App\Blocks\BlockField;
use App\Blocks\BlockType;
use App\Models\Site;
use Modules\Frontend\ThemeManager;

/**
 * A block type a theme describes in its theme.json and draws with its own
 * template. A site is offered it while it uses that theme, and a block made
 * earlier is still drawn by it afterwards.
 */
final class ThemeBlock extends BlockType
{
    /**
     * @param  string  $theme  The theme's folder.
     * @param  list<BlockField>  $values
     * @param  string  $file  The theme's template for this block.
     */
    public function __construct(
        private readonly string $theme,
        private readonly string $name,
        private readonly string $title,
        private readonly string $summary,
        private readonly array $values,
        private readonly string $file,
    ) {}

    public function key(): string
    {
        return "frontend.{$this->theme}.{$this->name}";
    }

    public function label(): string
    {
        return $this->title;
    }

    public function description(): string
    {
        return $this->summary;
    }

    public function icon(): string
    {
        return 'blocks';
    }

    public function fields(): array
    {
        return $this->values;
    }

    public function offered(Site $site): bool
    {
        return app(ThemeManager::class)->active($site)->name === $this->theme;
    }

    public function template(): string
    {
        return $this->file;
    }
}
