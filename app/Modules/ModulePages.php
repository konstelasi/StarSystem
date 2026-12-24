<?php

namespace App\Modules;

use App\Models\User;
use Illuminate\Contracts\Container\Container;

/**
 * The admin pages of the modules running in this request. Safe mode loads no
 * module, so it has none.
 */
class ModulePages
{
    /** The UI contract this StarSystem hands to pages, as names.ts does. */
    public const UI_CURRENT = 1;

    /** The oldest version a page can be built for and still be shown. */
    public const UI_OLDEST = 1;

    public function __construct(private readonly Container $container) {}

    /**
     * @return list<array{module: Manifest, page: ModulePage}>
     */
    public function all(): array
    {
        $pages = [];

        // Asked each time, so it always reflects the modules the loader has.
        foreach ($this->container->make(ModuleLoader::class)->loaded() as $manifest) {
            foreach ($manifest->pages as $page) {
                $pages[] = ['module' => $manifest, 'page' => $page];
            }
        }

        return $pages;
    }

    /**
     * @return array{module: Manifest, page: ModulePage}|null
     */
    public function find(string $slug, string $key): ?array
    {
        foreach ($this->all() as $found) {
            if ($found['module']->slug === $slug && $found['page']->key === $key) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The sidebar items for the pages the account may open.
     *
     * @return list<array{module: string, key: string, title: string, icon: string, group: string, href: string}>
     */
    public function nav(User $user): array
    {
        $items = [];

        foreach ($this->all() as ['module' => $module, 'page' => $page]) {
            if (! $user->can($page->qualifiedAbility($module->slug))) {
                continue;
            }

            $items[] = [
                'module' => $module->slug,
                'key' => $page->key,
                'title' => $page->title,
                'icon' => $page->icon,
                'group' => $page->group,
                'href' => route('admin.module-pages.show', ['module' => $module->slug, 'page' => $page->key], absolute: false),
            ];
        }

        return $items;
    }
}
