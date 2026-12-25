<?php

namespace Modules\Frontend;

use Illuminate\Support\HtmlString;

/**
 * Draws blocks with the theme's template for each type, or with the plain one
 * that comes with the module. PageRenderer says which theme and what every
 * template gets before a page is drawn.
 */
final class BlockRenderer
{
    private ?Theme $theme = null;

    /** @var array<string, mixed> */
    private array $shared = [];

    /** @var array<string, int> How often each block id was printed on this page. */
    private array $printed = [];

    /**
     * @param  array<string, mixed>  $shared  The variables every block's template gets besides the block.
     */
    public function with(Theme $theme, array $shared): void
    {
        $this->theme = $theme;
        $this->shared = $shared;
        $this->printed = [];
    }

    /**
     * @param  list<PresentedBlock>  $blocks
     */
    public function html(array $blocks): HtmlString
    {
        $html = '';

        foreach ($blocks as $block) {
            $inside = view()->file($this->template($block->type), [...$this->shared, 'block' => $block])->render();

            // A block with nothing to show leaves no empty box behind.
            if (trim($inside) === '') {
                continue;
            }

            // Two fields can hold the same id, and a page may not.
            $times = $this->printed[$block->id] = ($this->printed[$block->id] ?? 0) + 1;
            $id = $times === 1 ? $block->id : "{$block->id}-{$times}";
            $class = str_replace('.', '-', $block->type);
            $html .= '<div id="block-'.e($id).'" class="block block--'.e($class).'">'."\n".$inside."</div>\n";
        }

        return new HtmlString($html);
    }

    private function template(string $type): string
    {
        $own = dirname(__DIR__).'/views/blocks/';
        $file = $own.str_replace('.', '/', $type).'.blade.php';

        return $this->theme?->templatePath('blocks.'.$type) ?? (is_file($file) ? $file : $own.'default.blade.php');
    }
}
