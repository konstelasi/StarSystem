<?php

namespace App\Modules;

use Illuminate\Support\ServiceProvider;

/**
 * An optional base for a module's provider. Any ServiceProvider works;
 * this one also knows its module's manifest.
 *
 * Attach to extension points in boot(). The loader notes which module added
 * what, and if register() or boot() throws, switches the module off and drops
 * what it added (see SafeMode). Module providers can't be deferred.
 */
abstract class ModuleServiceProvider extends ServiceProvider
{
    protected Manifest $module;

    public function setManifest(Manifest $manifest): void
    {
        $this->module = $manifest;
    }

    /**
     * The public URL of a file in the module's assets folder.
     */
    protected function asset(string $path): string
    {
        return $this->module->assetUrl($path);
    }

    /**
     * The `can:` middleware for one of the module's own abilities, for its
     * routes. `can('view')` in a module with the slug "forms" is
     * `can:forms.view`. Declare the ability in `module.json` first, or
     * nobody will hold it.
     */
    protected function can(string $ability): string
    {
        return 'can:'.$this->module->slug.'.'.$ability;
    }
}
