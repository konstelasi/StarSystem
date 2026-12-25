<?php

namespace Modules\Frontend\Http;

use App\Http\AddressConflicts;
use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Sites\CurrentSite;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View;
use LogicException;
use Modules\Frontend\EntryPresenter;
use Modules\Frontend\FrontendMatch;
use Modules\Frontend\FrontendRouter;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\MarkdownPage;
use Modules\Frontend\PageHead;
use Modules\Frontend\PresentedEntry;
use Modules\Frontend\SiteLogo;
use Modules\Frontend\Theme;
use Modules\Frontend\ThemeManager;
use StarDust\Read\Entry;

/**
 * The site's public pages. It asks FrontendRouter what an address leads to,
 * turns the answer into the variables a theme's templates get and renders
 * the theme's template for it. Everything about how a page looks is the
 * theme's.
 *
 * These routes carry no session, cookies or CSRF, so a page is the same for
 * every visitor and can be kept for the next one.
 */
class FrontendController extends Controller
{
    public function __construct(
        private readonly FrontendRouter $router,
        private readonly ThemeManager $themes,
        private readonly EntryPresenter $presenter,
        private readonly PageHead $head,
        private readonly MarkdownPage $writer,
        private readonly FrontendSettings $settings,
        private readonly AddressConflicts $conflicts,
        private readonly CurrentSite $site,
        private readonly SiteLogo $logo,
    ) {}

    public function home(Request $request): Response
    {
        return $this->respond($request, '');
    }

    /**
     * Any address no other route answers. The folders and prefixes StarSystem
     * keeps for itself get the framework's plain 404, so a mistyped admin
     * address doesn't look like a page of the public site.
     */
    public function show(Request $request): Response
    {
        $path = trim($request->path(), '/');

        abort_if($this->conflicts->reserved($path), 404);

        return $this->respond($request, $path);
    }

    private function respond(Request $request, string $path): Response
    {
        $offered = $this->settings->offersMarkdown();
        $page = $offered ? $this->pageOfMarkdown($path) : null;
        $cursor = $request->query('after');
        $match = $this->router->resolve($page ?? $path, is_string($cursor) && $cursor !== '' ? $cursor : null);

        $headers = [
            'Cache-Control' => 'public, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // The same address can give either, so whoever keeps it has to
            // know what was asked for.
            ...($offered ? ['Vary' => 'Accept'] : []),
        ];

        if ($match->found() && ($page !== null || ($offered && $this->prefersMarkdown($request)))) {
            return $this->markdown($match, $headers);
        }

        $site = $this->site->get();
        $theme = $this->themes->active($site);

        // Replaced, not added to, so a second theme in one process (a test,
        // a queue worker) never sees the first one's templates.
        View::replaceNamespace('theme', [$theme->viewsPath()]);
        View::flushFinderCache();

        [$file, $data] = $this->variables($match, $theme);

        // The template is rendered from its file. The layout and the partials
        // it includes are found through the "theme" namespace above.
        $html = view()->file($file, [
            'site' => [
                'name' => $site->name,
                'locale' => $this->locale($site),
                'url' => url('/'),
                'logo' => $this->logo->file($site->name),
                'color' => $this->settings->color(),
            ],
            'theme' => $theme,
            'menu' => $this->menu($match, $this->locale($site)),
            'business' => $this->settings->business()->forTheme(),
            ...$data,
        ])->render();

        return response($html, $match->found() ? 200 : 404, $headers);
    }

    /**
     * The path of the page whose Markdown version this path names, so
     * "blog/hello" for "blog/hello.md" and "" for "index.md". Null when it
     * names none. No page has a dot in its address.
     */
    private function pageOfMarkdown(string $path): ?string
    {
        if (! str_ends_with($path, '.md') || $path === '.md') {
            return null;
        }

        return $path === 'index.md' ? '' : substr($path, 0, -3);
    }

    /**
     * Whether the reader asks for Markdown ahead of a web page, as some of
     * the tools assistants read pages with do. A browser never does.
     */
    private function prefersMarkdown(Request $request): bool
    {
        $wanted = $request->getAcceptableContentTypes();
        $markdown = array_search('text/markdown', $wanted, true);
        $html = array_search('text/html', $wanted, true);

        return $markdown !== false && ($html === false || $markdown < $html);
    }

    /**
     * It names the page as the original, so a search engine that finds both
     * lists the page.
     *
     * @param  array<string, string>  $headers
     */
    private function markdown(FrontendMatch $match, array $headers): Response
    {
        [$entry, $entries] = $this->presented($match);

        return response($this->writer->write($match, $entry, $entries), 200, [
            ...$headers,
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Link' => '<'.$this->head->page($match, $entry, $entries)['url'].'>; rel="canonical"',
        ]);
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
                    'route' => ['label' => $match->route->label, 'path' => $match->route->path],
                    'next' => $match->next === null ? null : $address.'?after='.rawurlencode($match->next),
                    'page' => $this->head->page($match, entries: $entries),
                ],
            ];
        }

        return [$this->template($theme, ['404']), ['page' => $this->head->page($match)]];
    }

    /**
     * The home link and a link for each published model that has a list.
     *
     * @return list<array{label: string, url: string, current: bool}>
     */
    private function menu(FrontendMatch $match, string $locale): array
    {
        $items = [['label' => (string) __('Home', [], $locale), 'url' => url('/'), 'current' => $match->kind === FrontendMatch::HOME]];

        foreach ($match->routes as $route) {
            if ($route->list && ! $route->isRoot()) {
                $items[] = [
                    'label' => $route->label,
                    'url' => url($route->path),
                    'current' => $match->kind === FrontendMatch::LIST && $match->route?->path === $route->path,
                ];
            }
        }

        return $items;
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
