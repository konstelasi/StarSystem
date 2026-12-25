<?php

namespace Modules\Frontend\Blocks;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use Modules\Frontend\EntryPresenter;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\FrontendRouter;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\ListOrder;
use Modules\Frontend\OldAddress;
use Modules\Frontend\PresentedEntry;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotIndexedException;
use StarDust\Read\Entry;

/**
 * The first published entries of the list at an address of the site, in that
 * list's order, as anyone may see them. One page reads each list once,
 * however many blocks ask for it.
 */
final class NewestEntries
{
    /** The most one block shows. */
    public const MOST = 12;

    /** @var array<string, array{route: FrontendRoute, model: SchemaModel, rows: list<Entry>}|null> By the address asked for. */
    private array $read = [];

    /** @var array<string, array<int, PresentedEntry>> By the list's address and the entry's id. */
    private array $presented = [];

    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly PublicAccess $access,
        private readonly ListOrder $order,
        private readonly EntryPresenter $presenter,
        private readonly FrontendRouter $router,
    ) {}

    /**
     * Forgets what was read, before another page is drawn.
     */
    public function forget(): void
    {
        $this->read = [];
        $this->presented = [];
    }

    /**
     * @param  string  $address  As a person writes it, such as "news", "/News" or the list's full web address.
     *                           A former one of a list counts, and an unknown one gives nothing.
     * @return list<PresentedEntry>
     */
    public function of(string $address, int $count): array
    {
        $path = $this->path($address);

        if (! array_key_exists($path, $this->read)) {
            $this->read[$path] = $this->read($path);
        }

        $list = $this->read[$path];

        if ($list === null) {
            return [];
        }

        // Only what is shown is presented, since that reads its files and links.
        return array_map(
            fn (Entry $row) => $this->presented[$list['route']->path][$row->id] ??= $this->presenter->present($row, $list['model'], $list['route'], withLists: false),
            array_slice($list['rows'], 0, $count),
        );
    }

    /**
     * Whether the address, written as for of(), is one of this website's lists.
     * A list with nothing to show yet is still one.
     */
    public function hasList(string $address): bool
    {
        $path = $this->path($address);

        return preg_match(FrontendSettings::ADDRESS_PATTERN, $path) === 1 && $this->route($this->settings->routes(), $path) !== null;
    }

    private function path(string $address): string
    {
        $path = mb_strtolower(trim((string) parse_url(trim($address), PHP_URL_PATH), '/'));
        // A pasted web address holds the folder StarSystem is installed in.
        $folder = mb_strtolower(trim((string) parse_url(url('/'), PHP_URL_PATH), '/'));

        return $folder !== '' && str_starts_with($path, $folder.'/') ? substr($path, strlen($folder) + 1) : $path;
    }

    /**
     * The row of the address table for this path, under its present address or a former one.
     *
     * @param  list<FrontendRoute>  $table
     */
    private function route(array $table, string $path): ?FrontendRoute
    {
        $routes = collect($table);
        $route = $routes->first(fn (FrontendRoute $route) => $route->path === $path);

        if ($route !== null) {
            return $route;
        }

        // The list may have been given another address since the block was made.
        $moved = OldAddress::query()->where('path', $path)->whereNull('entry_id')->whereNull('target')->value('model_id');

        return $moved === null ? null : $routes->first(fn (FrontendRoute $route) => $route->modelId === (int) $moved && ! $route->isRoot());
    }

    /**
     * The list at this path and its entries that have a page, or null when
     * there is no list to show.
     *
     * @return array{route: FrontendRoute, model: SchemaModel, rows: list<Entry>}|null
     */
    private function read(string $path): ?array
    {
        // Anything else is no list's address, and the root holds pages.
        if (preg_match(FrontendSettings::ADDRESS_PATTERN, $path) !== 1) {
            return null;
        }

        $table = $this->settings->routes();
        $route = $this->route($table, $path);

        if ($route === null) {
            return null;
        }

        $model = SchemaModel::query()->find($route->modelId);
        $public = $model === null || $model->isDeleting() ? null : $this->access->forModel($model);

        if ($public === null) {
            return null;
        }

        try {
            $page = $this->order->page($route, $model, $public, null, self::MOST);
        } catch (FieldNotIndexedException|FieldNotFilterableException $e) {
            // As on the list's own page, nothing is shown rather than drafts.
            report($e);

            return null;
        }

        /** @var SchemaField|null $field */
        $field = $model->fields->firstWhere('id', $route->slugField);
        $slug = $field->key ?? '';

        return ['route' => $route, 'model' => $model, 'rows' => array_values(array_filter(
            $page->rows,
            fn (Entry $row) => $this->router->hasPage($table, $route, (string) ($row->fields[$slug] ?? '')),
        ))];
    }
}
