<?php

namespace Modules\Frontend;

use App\Models\Site;
use App\Sites\CurrentSite;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use LogicException;
use Modules\Frontend\Blocks\ContactBlock;
use Modules\Frontend\Contact\ContactForm;
use StarDust\Read\Entry;

/**
 * Draws a page of the site from what an address leads to. It turns a
 * FrontendMatch into the variables a theme's templates get and renders the
 * theme's template for it, or writes the same page as Markdown. It reads no
 * address and sends no response, so whoever picks the match decides who may
 * see it.
 */
final class PageRenderer
{
    /** Stands where $contact is printed until it is known whether a block has the form. */
    private const FORM_PLACE = '<!--contact-form-place-->';

    public function __construct(
        private readonly ThemeManager $themes,
        private readonly EntryPresenter $presenter,
        private readonly PageHead $head,
        private readonly Menu $menu,
        private readonly MarkdownPage $writer,
        private readonly FrontendSettings $settings,
        private readonly CurrentSite $site,
        private readonly SiteLogo $logo,
        private readonly BlockRenderer $blocks,
        private readonly ContactForm $contact,
    ) {}

    /**
     * The page in the current site's theme. A match that found nothing gives
     * the theme's 404 page.
     *
     * @param  array<string, string>  $typed  What a visitor typed into a contact form that was refused.
     * @param  array<string, string>  $problems  Why it was refused, by field.
     * @param  bool  $sent  Whether a visitor has just sent a message from this page.
     * @param  bool  $closed  Whether the form takes nothing, on a page visitors can't see yet.
     * @param  bool  $preview  Whether someone who edits is looking, who is told of a block that failed.
     */
    public function html(FrontendMatch $match, array $typed = [], array $problems = [], bool $sent = false, bool $closed = false, bool $preview = false): string
    {
        $site = $this->site->get();
        $theme = $this->themes->active($site);

        // Replaced, not added to, so a second theme in one process (a test,
        // a queue worker) never sees the first one's templates.
        View::replaceNamespace('theme', [$theme->viewsPath()]);
        View::flushFinderCache();

        [$file, $data] = $this->variables($match, $theme);

        $shared = [
            'site' => [
                'name' => $site->name,
                'locale' => $this->locale($site),
                'url' => url('/'),
                'logo' => $this->logo->file($site->name),
                'color' => $this->settings->color(),
            ],
            'theme' => $theme,
            'business' => $this->settings->business()->forTheme(),
        ];

        $form = $this->contact->html($match, $typed, $problems, $sent, $closed);
        $this->blocks->with($theme, $shared, $form, $preview);
        $inBlock = $form->isNotEmpty() && $this->hasFormBlock($data['entry'] ?? null);

        // The template is rendered from its file. The layout and the partials
        // it includes are found through the "theme" namespace above.
        $html = view()->file($file, [
            ...$shared,
            'menu' => $this->menu->items($match, $this->locale($site)),
            'contact' => $inBlock ? new HtmlString(self::FORM_PLACE) : $form,
            ...$data,
        ])->render();

        if (! $inBlock) {
            return $html;
        }

        // A theme needn't print the blocks, and then the form stays where the theme puts it.
        return str_replace(self::FORM_PLACE, str_contains($html, 'id="contact-form"') ? '' : (string) $form, $html);
    }

    /**
     * The page as plain Markdown. Only a match that found something has one.
     */
    public function markdown(FrontendMatch $match): string
    {
        [$entry, $entries] = $this->presented($match);

        return $this->writer->write($match, $entry, $entries);
    }

    /**
     * The address search engines know the page by.
     */
    public function canonical(FrontendMatch $match): string
    {
        [$model, $route] = [$match->model, $match->route];

        // The title and address are enough, so no file or link is read again.
        $entry = $model === null || $route === null || $match->entry === null
            ? null
            : $this->presenter->outline($match->entry, $model, $route);

        return $this->head->page($match, $entry)['url'];
    }

    private function hasFormBlock(?PresentedEntry $entry): bool
    {
        foreach ($entry?->fields() ?? [] as $field) {
            foreach ($entry->blocks($field['key']) as $block) {
                if ($block->type === ContactBlock::KEY) {
                    return true;
                }
            }
        }

        return false;
    }

    private function locale(Site $site): string
    {
        return $site->locale ?: config()->string('app.locale');
    }

    /**
     * The entry a page shows, and the entries a list shows.
     *
     * @return array{PresentedEntry|null, list<PresentedEntry>}
     */
    private function presented(FrontendMatch $match): array
    {
        [$model, $route] = [$match->model, $match->route];

        if ($model === null || $route === null) {
            return [null, []];
        }

        return [
            $match->entry === null ? null : $this->presenter->present($match->entry, $model, $route),
            array_map(fn (Entry $row) => $this->presenter->present($row, $model, $route), $match->page->rows ?? []),
        ];
    }

    /**
     * The file of the template to render and the variables that are its own.
     *
     * @return array{string, array<string, mixed>}
     */
    private function variables(FrontendMatch $match, Theme $theme): array
    {
        [$entry, $entries] = $this->presented($match);

        if ($match->kind === FrontendMatch::HOME) {
            return [$this->template($theme, ['home']), ['entry' => $entry, 'page' => $this->head->page($match, $entry)]];
        }

        if ($match->kind === FrontendMatch::ENTRY) {
            return [
                $this->template($theme, ['entry-'.$match->model->slug, 'entry']),
                [
                    'entry' => $entry,
                    'model' => ['slug' => $match->model->slug, 'label' => $match->model->label],
                    'page' => $this->head->page($match, $entry),
                ],
            ];
        }

        if ($match->kind === FrontendMatch::LIST) {
            $address = url($match->route->path);

            return [
                $this->template($theme, ['list-'.$match->model->slug, 'list']),
                [
                    'entries' => $entries,
                    'model' => ['slug' => $match->model->slug, 'label' => $match->model->label],
                    'route' => ['label' => $match->route->label, 'path' => $match->route->path, 'newest_first' => $match->route->orderField === null],
                    'next' => $match->next === null ? null : $address.'?after='.rawurlencode($match->next),
                    'page' => $this->head->page($match, entries: $entries),
                ],
            ];
        }

        return [$this->template($theme, ['404']), ['page' => $this->head->page($match)]];
    }

    /**
     * The file of the first of the templates the theme has. A theme that
     * lacks the last one is broken, and says so in the log instead of
     * showing a blank page.
     *
     * @param  non-empty-list<string>  $candidates  Most specific first.
     */
    private function template(Theme $theme, array $candidates): string
    {
        foreach ($candidates as $name) {
            $file = $theme->templatePath($name);

            if ($file !== null) {
                return $file;
            }
        }

        throw new LogicException("The theme [{$theme->name}] has no [".end($candidates).'] template.');
    }
}
