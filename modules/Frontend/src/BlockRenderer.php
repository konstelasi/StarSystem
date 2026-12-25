<?php

namespace Modules\Frontend;

use App\Blocks\BlockTypeRegistry;
use App\Modules\SafeMode;
use Closure;
use Illuminate\Support\HtmlString;
use Illuminate\View\Factory;
use Modules\Frontend\Blocks\AddsValues;
use Modules\Frontend\Blocks\NewestEntries;
use RuntimeException;
use Throwable;

/**
 * Draws blocks with the theme's template for each type, or else with the plain
 * one that comes with the type. PageRenderer says which theme and what every
 * template gets before a page is drawn. A block that fails is left out and the
 * rest of the page is drawn.
 */
final class BlockRenderer
{
    private ?Theme $theme = null;

    /** @var array<string, mixed> */
    private array $shared = [];

    /** @var array<string, int> How often each block id was printed on this page. */
    private array $printed = [];

    private ?HtmlString $form = null;

    private bool $preview = false;

    /** @var array<string, true> The types whose failure this request has reported. */
    private array $reported = [];

    public function __construct(
        private readonly BlockTypeRegistry $types,
        private readonly NewestEntries $newest,
        private readonly SafeMode $safeMode,
    ) {}

    /**
     * @param  array<string, mixed>  $shared  The variables every block's template gets besides the block.
     * @param  HtmlString  $form  The contact form as it stands on this page, empty on every other.
     * @param  bool  $preview  Whether the reader is someone who edits, and is told where a block failed.
     */
    public function with(Theme $theme, array $shared, HtmlString $form, bool $preview = false): void
    {
        $this->preview = $preview;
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
            $module = $this->types->module($block->type);
            $views = app(Factory::class);
            $before = clone $views;

            try {
                $added = $type instanceof AddsValues ? $type->values($block) : [];
                $file = $this->template($block->type);

                // The theme in use answers for its own templates, not a module.
                if ($file === $this->theme?->templatePath('blocks.'.$block->type)) {
                    $module = null;
                }

                $inside = $views->file($file, [...$added, ...$this->shared, 'block' => $block])->render();
            } catch (Throwable $e) {
                $this->restore($views, $before);
                $this->report($block->type, $module, $e);
                // A visitor only misses the block. Whoever edits has to find out.
                $inside = $this->preview ? $this->notice($type?->label() ?? $block->type) : '';
            }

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
     * A view that fails throws away the sections and stacks of every view
     * around it, and the page could not be finished without them.
     */
    private function restore(Factory $views, Factory $before): void
    {
        Closure::bind(function () use ($views, $before) {
            foreach (get_object_vars($before) as $name => $value) {
                $views->{$name} = $value;
            }
        }, null, Factory::class)();
    }

    /**
     * Once for each type, or a page of many such blocks would fill the log.
     */
    private function report(string $type, ?string $module, Throwable $e): void
    {
        if (isset($this->reported[$type])) {
            return;
        }

        $this->reported[$type] = true;
        $why = "Its block type {$type} could not be drawn: ".SafeMode::describe($e);
        $logged = new RuntimeException("The block type {$type} could not be drawn: ".SafeMode::describe($e), previous: $e);

        if ($module === null) {
            report($logged);
        } else {
            $this->safeMode->note($module, $why, $logged);
        }
    }

    /**
     * The colours are in the tag itself, so no theme hides the sentence by
     * accident.
     */
    private function notice(string $label): string
    {
        $style = 'margin:16px 0;padding:12px 16px;border:2px dashed #b45309;background:#fffbeb;color:#78350f;font:15px/1.5 system-ui,sans-serif';

        return '<p style="'.$style.'">'.e("This block ({$label}) could not be shown. The reason is in the log.").'</p>'."\n";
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
