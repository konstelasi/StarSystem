<?php

namespace Modules\Frontend;

use App\Blocks\BlockTypeRegistry;
use Illuminate\Support\HtmlString;
use Modules\Frontend\Blocks\AddsValues;
use Modules\Frontend\Blocks\NewestEntries;

/**
 * Draws blocks with the theme's template for each type, or else with the plain
 * one that comes with the type. PageRenderer says which theme and what every
 * template gets before a page is drawn.
 */
final class BlockRenderer
{
    private ?Theme $theme = null;

    /** @var array<string, mixed> */
    private array $shared = [];

    /** @var array<string, int> How often each block id was printed on this page. */
    private array $printed = [];

    private ?HtmlString $form = null;

    public function __construct(
        private readonly BlockTypeRegistry $types,
        private readonly NewestEntries $newest,
    ) {}

    /**
     * @param  array<string, mixed>  $shared  The variables every block's template gets besides the block.
     * @param  HtmlString  $form  The contact form as it stands on this page, empty on every other.
     */
    public function with(Theme $theme, array $shared, HtmlString $form): void
    {
        $this->form = $form;
        $this->theme = $theme;
        $this->shared = $shared;
        $this->printed = [];
        $this->newest->forget();
    }

    public function form(): HtmlString
    {
        return $this->form ?? new HtmlString('');
    }

    /**
     * @param  list<PresentedBlock>  $blocks
     */
    public function html(array $blocks): HtmlString
    {
        $html = '';

        foreach ($blocks as $block) {
            $type = $this->types->find($block->type);
            $added = $type instanceof AddsValues ? $type->values($block) : [];
            $inside = view()->file($this->template($block->type), [...$added, ...$this->shared, 'block' => $block])->render();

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

    /**
     * The theme's own template, then the one the type brings, then the plain
     * one of this module. A dot in a type's key is a folder below views/blocks/.
     */
    private function template(string $type): string
    {
        $theme = $this->theme?->templatePath('blocks.'.$type);

        if ($theme !== null) {
            return $theme;
        }

        $brought = $this->types->find($type)?->template();

        if ($brought !== null && is_file($brought)) {
            return $brought;
        }

        $own = dirname(__DIR__).'/views/blocks/';
        $file = $own.str_replace('.', '/', $type).'.blade.php';

        return is_file($file) ? $file : $own.'default.blade.php';
    }
}
