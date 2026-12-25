<?php

namespace App\Modules;

/**
 * One admin page a module lists under "pages" in its module.json, as
 * Manifest checked it.
 */
final class ModulePage
{
    /**
     * @param  string  $key  Names the page in its address, /admin/pages/{module}/{key}.
     * @param  string  $ability  One of the module's own abilities, by short name. Only accounts that hold it see the page.
     * @param  string  $script  The page's prebuilt ES module, a path inside the module's assets folder.
     * @param  string|null  $style  The page's stylesheet, inside the same folder.
     * @param  string  $component  The named export of the script that is the page.
     * @param  class-string<ModulePageProps>  $props  The class in the module that gives the page its data.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly string $icon,
        public readonly string $group,
        public readonly string $ability,
        public readonly string $script,
        public readonly ?string $style,
        public readonly string $component,
        public readonly string $props,
    ) {}

    public function qualifiedAbility(string $slug): string
    {
        return "{$slug}.{$this->ability}";
    }
}
