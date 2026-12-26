<?php

namespace Modules\Frontend;

use App\Http\AddressConflicts;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use Illuminate\Database\Eloquent\Collection;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotIndexedException;
use StarDust\Exception\InvalidCursorException;
use StarDust\Read\Entry;
use StarDust\Read\EntryPage;

/**
 * Turns an address on the public site into what it shows, using the
 * address table and nothing else. It decides nothing about how a page
 * looks.
 *
 * With the table
 *
 *     Pages  (no address, home page "home")      Posts  (address "blog", with a list)
 *
 * "" is the Pages entry "home", "about" is the Pages entry "about", "blog"
 * is a list of Posts and "blog/hello" is the Posts entry "hello".
 */
class FrontendRouter
{
    /** Most segments an address can have: the model's address and a slug. */
    private const MOST_SEGMENTS = 2;

    /** How many entries a list shows at once. */
    public const LIST_SIZE = 12;

    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly PublicAccess $access,
        private readonly AddressLookup $addresses,
        private readonly AddressConflicts $conflicts,
        private readonly ListOrder $order,
    ) {}

    /**
     * @param  list<FrontendRoute>|null  $routes  The address table, from a caller that has read it already.
     * @param  AddressedModels|null  $read  What read() gave for those routes, from a caller that follows many addresses.
     */
    public function resolve(string $path, ?string $cursor = null, ?array $routes = null, ?AddressedModels $read = null): FrontendMatch
    {
        $routes ??= $this->settings->routes();

        return $this->lookup($routes, $path, $cursor, $read)->withRoutes($routes);
    }

    /**
     * What following an address asks about the models of the table, to hand
     * to resolve() for each of many addresses.
     *
     * @param  list<FrontendRoute>  $routes
     */
    public function read(array $routes): AddressedModels
    {
        $public = [];

        foreach ($this->access->models() as $row) {
            $public[$row->modelId] = $row;
        }

        return new AddressedModels($this->models($routes)->load('fields'), $public);
    }

    /**
     * @param  list<FrontendRoute>  $routes
     */
    private function lookup(array $routes, string $path, ?string $cursor, ?AddressedModels $read): FrontendMatch
    {
        if ($routes === []) {
            return $this->isHome($path) ? new FrontendMatch(FrontendMatch::HOME) : FrontendMatch::none();
        }

        $models = $read->models ?? $this->models($routes);
        $root = $this->first($routes, fn (FrontendRoute $route) => $route->isRoot());

        if ($this->isHome($path)) {
            return $this->home($root, $root === null ? null : $models[$root->modelId] ?? null, $read);
        }

        $segments = explode('/', trim($path, '/'));

        if (count($segments) > self::MOST_SEGMENTS || array_filter($segments, $this->isSlug(...)) !== $segments) {
            return FrontendMatch::none();
        }

        if (count($segments) === 2) {
            $route = $this->first($routes, fn (FrontendRoute $route) => $route->path === $segments[0]);

            return $route === null ? FrontendMatch::none() : $this->entry($route, $models[$route->modelId] ?? null, $segments[1], $read);
        }

        $list = $this->first($routes, fn (FrontendRoute $route) => $route->path === $segments[0] && $route->list);

        if ($list !== null) {
            return $this->list($list, $models[$list->modelId] ?? null, $cursor, $read);
        }

        return $root === null ? FrontendMatch::none() : $this->entry($root, $models[$root->modelId] ?? null, $segments[0], $read);
    }

    /**
     * @param  list<FrontendRoute>  $routes
     * @return Collection<int, SchemaModel> By id.
     */
    private function models(array $routes): Collection
    {
        return SchemaModel::query()->whereIn('id', array_map(fn (FrontendRoute $route) => $route->modelId, $routes))->get()->keyBy('id');
    }

    private function publicAs(SchemaModel $model, ?AddressedModels $read): ?PublicModel
    {
        return $read === null ? $this->access->forModel($model) : $read->public[$model->id] ?? null;
    }

    private function home(?FrontendRoute $root, ?SchemaModel $model, ?AddressedModels $read): FrontendMatch
    {
        if ($root === null || $model === null) {
            return new FrontendMatch(FrontendMatch::HOME);
        }

        $entry = $root->homeSlug === null ? null : $this->bySlug($model, $root, $root->homeSlug, $read);

        return new FrontendMatch(FrontendMatch::HOME, $root, $model, $entry);
    }

    private function entry(FrontendRoute $route, ?SchemaModel $model, string $slug, ?AddressedModels $read): FrontendMatch
    {
        $entry = $model === null ? null : $this->bySlug($model, $route, $slug, $read);

        return $entry === null ? FrontendMatch::none() : new FrontendMatch(FrontendMatch::ENTRY, $route, $model, $entry);
    }

    private function list(FrontendRoute $route, ?SchemaModel $model, ?string $cursor, ?AddressedModels $read): FrontendMatch
    {
        $public = $model === null ? null : $this->publicAs($model, $read);

        if ($model === null || $public === null) {
            return FrontendMatch::none();
        }

        try {
            $page = $this->order->page($route, $model, $public, $cursor, self::LIST_SIZE);
        } catch (InvalidCursorException) {
            // A bookmark from before the entries or their order changed, or
            // a made-up one: the first page is the answer.
            return $this->list($route, $model, null, $read);
        } catch (FieldNotIndexedException|FieldNotFilterableException $e) {
            report($e);

            $page = new EntryPage([], null, self::LIST_SIZE);
        }

        // The entry this address goes on from can have lost its place, such as
        // an event that is over by now. The first page is the answer then too.
        if ($cursor !== null && $page->rows === []) {
            return $this->list($route, $model, null, $read);
        }

        return new FrontendMatch(FrontendMatch::LIST, $route, $model, page: $page, next: $page->nextCursor?->opaque, after: $cursor);
    }

    private function bySlug(SchemaModel $model, FrontendRoute $route, string $slug, ?AddressedModels $read): ?Entry
    {
        $public = $this->publicAs($model, $read);

        return $public === null ? null : $this->addresses->bySlug($model, $public, $route, $slug);
    }

    /**
     * Whether an entry with this slug has a page. One written before its model
     * had an address can hold any text there, and a list at the same address
     * wins over an entry at the root.
     *
     * @param  list<FrontendRoute>  $routes
     */
    public function hasPage(array $routes, FrontendRoute $route, string $slug): bool
    {
        if (! $this->isSlug($slug)) {
            return false;
        }

        return ! $route->isRoot() || (! $this->conflicts->reserved($slug)
            && $this->first($routes, fn (FrontendRoute $other) => $other->path === $slug && $other->list) === null);
    }

    private function isHome(string $path): bool
    {
        return trim($path, '/') === '';
    }

    /**
     * A segment of an address or an entry's slug: lowercase words joined
     * by single hyphens. Anything else can't be a slug, so StarDust is
     * never asked about it.
     */
    private function isSlug(string $segment): bool
    {
        return strlen($segment) <= 120 && preg_match(FrontendSettings::ADDRESS_PATTERN, $segment) === 1;
    }

    /**
     * @param  list<FrontendRoute>  $routes
     * @param  callable(FrontendRoute): bool  $test
     */
    private function first(array $routes, callable $test): ?FrontendRoute
    {
        foreach ($routes as $route) {
            if ($test($route)) {
                return $route;
            }
        }

        return null;
    }
}
