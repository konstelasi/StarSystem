<?php

namespace Modules\Frontend;

use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicEntries;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotIndexedException;
use StarDust\Filter\Ast\LeafNode;
use StarDust\Read\SortDirection;
use StarDust\Read\SortSpec;

/**
 * The links a theme gets as $menu: the home page, then the pages at the root
 * address that have the menu box ticked, then each model that has a list.
 * The Website page can put everything after Home in another order.
 */
final class Menu
{
    /** How many ticked pages the menu holds, so it stays a menu. */
    public const MOST_PAGES = 8;

    public function __construct(
        private readonly PublicAccess $access,
        private readonly PublicEntries $public,
        private readonly FrontendRouter $router,
        private readonly EntryPresenter $presenter,
        private readonly FrontendSettings $settings,
    ) {}

    /**
     * @return list<array{label: string, url: string, current: bool}>
     */
    public function items(FrontendMatch $match, string $locale): array
    {
        $home = ['label' => (string) __('Home', [], $locale), 'url' => url('/'), 'current' => $match->kind === FrontendMatch::HOME];

        return [$home, ...array_map(
            fn (array $line) => ['label' => $line['label'], 'url' => $line['url'], 'current' => $line['current']],
            $this->lines($match),
        )];
    }

    /**
     * Every line after Home, in the chosen order, each with a key that names
     * the page or the list it leads to.
     *
     * @return list<array{key: string, label: string, url: string, current: bool}>
     */
    public function lines(FrontendMatch $match): array
    {
        $lines = [];

        foreach ($match->routes as $route) {
            if ($route->isRoot() && $route->menuField !== null) {
                array_push($lines, ...$this->pages($match, $route, $route->menuField));
            }
        }

        foreach ($match->routes as $route) {
            if ($route->list && ! $route->isRoot()) {
                $lines[] = [
                    'key' => "list:{$route->modelId}",
                    'label' => $route->label,
                    'url' => url($route->path),
                    'current' => $match->kind === FrontendMatch::LIST && $match->route?->path === $route->path,
                ];
            }
        }

        $places = array_flip($this->settings->menu());

        // The sort is stable, so lines with no chosen place stay as they were, after the others.
        usort($lines, fn (array $a, array $b) => ($places[$a['key']] ?? PHP_INT_MAX) <=> ($places[$b['key']] ?? PHP_INT_MAX));

        return $lines;
    }

    /**
     * The public pages with the box ticked, oldest first, so a new one joins
     * at the end. The home page is left out, since Home already leads there.
     *
     * @return list<array{key: string, label: string, url: string, current: bool}>
     */
    private function pages(FrontendMatch $match, FrontendRoute $route, string $menuField): array
    {
        $model = SchemaModel::query()->find($route->modelId);
        $public = $model === null ? null : $this->access->forModel($model);
        $box = $model?->fields->firstWhere('id', $menuField);

        if ($model === null || $public === null || $box === null) {
            return [];
        }

        $slugKey = $model->fields->firstWhere('id', $route->slugField)->key ?? '';
        $titleKey = $model->fields->firstWhere('id', $route->titleField)->key ?? '';

        try {
            // One more than fits, since the home page may be among them.
            $page = $this->public->page($model, $public, null, self::MOST_PAGES + 1, LeafNode::local($box->key, 'eq', 1), SortSpec::byCreatedAt(SortDirection::Asc), array_values(array_unique([$slugKey, $titleKey])));
        } catch (FieldNotIndexedException|FieldNotFilterableException $e) {
            report($e);

            return [];
        }

        $items = [];

        foreach ($page->rows as $row) {
            $slug = (string) ($row->fields[$slugKey] ?? '');

            if ($slug === $route->homeSlug || ! $this->router->hasPage($match->routes, $route, $slug)) {
                continue;
            }

            $entry = $this->presenter->outline($row, $model, $route);
            $items[] = [
                'key' => "page:{$row->id}",
                'label' => $entry->title,
                'url' => $entry->url,
                'current' => $match->kind === FrontendMatch::ENTRY && $match->entry?->id === $row->id && $match->route?->modelId === $route->modelId,
            ];
        }

        return array_slice($items, 0, self::MOST_PAGES);
    }
}
