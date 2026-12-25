<?php

namespace Modules\Frontend;

use App\Http\AddressConflicts;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use Illuminate\Support\Str;
use StarDust\Read\Entry;

/**
 * The page one saved entry has on the site, asked from the entry's side. A
 * visitor comes with an address and FrontendRouter answers only with what is
 * public. This starts from the entry, so it also finds the page of a draft.
 * Whoever draws a match from here has to check who is asking.
 */
final class DraftPage
{
    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly FrontendRouter $router,
        private readonly EntryPresenter $presenter,
        private readonly AddressConflicts $conflicts,
    ) {}

    /**
     * What the entry's page would be once it is public. Null when its model
     * has no address or the entry can't have a page under it.
     */
    public function match(SchemaModel $model, Entry $entry): ?FrontendMatch
    {
        $routes = $this->settings->routes();

        foreach ($routes as $route) {
            if ($route->modelId !== $model->id) {
                continue;
            }

            $slug = $this->slug($model, $route, $entry);

            if ($slug === null) {
                return null;
            }

            $home = $route->isRoot() && $slug === $route->homeSlug;

            if (! $home && ! $this->router->hasPage($routes, $route, $slug)) {
                return null;
            }

            return (new FrontendMatch($home ? FrontendMatch::HOME : FrontendMatch::ENTRY, $route, $model, $entry))->withRoutes($routes);
        }

        return null;
    }

    /**
     * The address visitors find the entry of a match at, or null when they
     * don't see it. It is asked of the router they go through, so a draft, a
     * private model or an address something else answers gives null.
     */
    public function liveAddress(FrontendMatch $match): ?string
    {
        [$model, $route, $entry] = [$match->model, $match->route, $match->entry];
        $slug = $model === null || $route === null || $entry === null ? null : $this->slug($model, $route, $entry);

        if ($slug === null) {
            return null;
        }

        $url = $this->presenter->address($route, $slug);
        $path = trim(Str::after($url, url('/')), '/');

        // An older entry may hold an address that a page of StarSystem or of
        // another module answers, and the public pages come after those.
        if ($this->conflicts->uses(Str::before($path, '/'))) {
            return null;
        }

        // The address may lead to a list or to another entry with the same slug.
        return $this->router->resolve($path)->entry?->id === $entry->id ? $url : null;
    }

    private function slug(SchemaModel $model, FrontendRoute $route, Entry $entry): ?string
    {
        /** @var SchemaField|null $field */
        $field = $model->fields->firstWhere('id', $route->slugField);
        $slug = $field === null ? null : $entry->fields[$field->key] ?? null;

        return is_string($slug) && $slug !== '' ? $slug : null;
    }
}
