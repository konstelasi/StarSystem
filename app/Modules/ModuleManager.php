<?php

namespace App\Modules;

use App\Access\Ability;
use App\Models\Module;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Finds modules in the modules folder and in vendor/, and changes their
 * state. A module that Composer installed is switched on and off here, and
 * only Composer updates or removes it.
 *
 * Module migrations live in `<Module>/database/migrations/` and run when
 * the module is enabled, and again when an upgrade is applied; the
 * migrations table remembers which have run. Disabling keeps a module's
 * tables. A table has to be named after the slug, such as
 * `mod_example_notes`. Name the migration files after it too
 * (`2026_01_01_000000_create_mod_example_notes_table.php`), because every
 * migration shares the one migrations table. A name that is in use there is
 * refused.
 */
class ModuleManager
{
    /**
     * The modules that ship with StarSystem, folder by slug. A manifest that
     * says "bundled" is not enough, since anyone can write that into one.
     */
    public const SHIPPED = ['frontend' => 'Frontend'];

    /** @var array<string, Manifest|InvalidManifest>|null */
    private ?array $packages = null;

    public function __construct(
        private readonly ModuleAutoloader $autoloader,
        private readonly ComposerModules $composer,
        private readonly ModuleTables $tables,
        private readonly Container $container,
    ) {}

    public function path(string $name = ''): string
    {
        $root = rtrim(config()->string('modules.path'), '/\\');

        return $name === '' ? $root : $root.DIRECTORY_SEPARATOR.$name;
    }

    /**
     * Where the old copy of a module waits while an upgrade takes its place.
     */
    public function replacedPath(string $name): string
    {
        return $this->path('.old-'.$name);
    }

    public function coreVersion(): string
    {
        return config()->string('modules.core_version');
    }

    /**
     * Every module on this install, with its manifest or what's wrong with
     * it. A folder is left out when a Composer package holds the same module,
     * because Composer already loads that one's classes.
     *
     * @return array<string, Manifest|InvalidManifest> By package name or folder name.
     */
    public function discover(): array
    {
        $packages = $this->packages();

        return $packages + array_filter(
            $this->folders(),
            fn (Manifest|InvalidManifest $found) => $found instanceof InvalidManifest || $this->package($found->slug) === null,
        );
    }

    /**
     * The module as Composer installed it, or null when Composer doesn't
     * have it.
     */
    private function package(string $slug): ?Manifest
    {
        foreach ($this->packages() as $manifest) {
            if ($manifest instanceof Manifest && $manifest->slug === $slug) {
                return $manifest;
            }
        }

        return null;
    }

    /**
     * @return array<string, Manifest|InvalidManifest> By package name.
     */
    private function packages(): array
    {
        if ($this->packages !== null) {
            return $this->packages;
        }

        $found = [];
        $slugs = [];

        foreach ($this->composer->folders() as $package => $path) {
            try {
                $manifest = Manifest::load($path, $package);
                $found[$package] = isset($slugs[$manifest->slug])
                    ? new InvalidManifest("The package {$slugs[$manifest->slug]} holds the module {$manifest->slug} too, and that one is used.")
                    : $manifest;
                $slugs[$manifest->slug] ??= $package;
            } catch (InvalidManifest $e) {
                $found[$package] = $e;
            }
        }

        return $this->packages = $found;
    }

    /**
     * Every folder in the modules folder, with its manifest or what's wrong
     * with it.
     *
     * @return array<string, Manifest|InvalidManifest> By folder name.
     */
    private function folders(): array
    {
        $found = [];

        foreach ($this->entries() as $entry) {
            if (str_starts_with($entry, '.old-')) {
                $this->finishSwap(substr($entry, 5));
            }
        }

        foreach ($this->entries() as $folder) {
            // Dot folders are staging areas and editor clutter, not modules.
            if (str_starts_with($folder, '.') || ! is_dir($this->path($folder))) {
                continue;
            }

            try {
                $found[$folder] = $this->read($folder);
            } catch (InvalidManifest $e) {
                $found[$folder] = $e;
            }
        }

        return $found;
    }

    /**
     * The module a row in the database stands for, from Composer when it has
     * the module and from its folder otherwise.
     *
     * @throws InvalidManifest
     */
    public function locate(string $slug, string $folder): Manifest
    {
        return $this->package($slug) ?? $this->read($folder);
    }

    /**
     * @throws InvalidManifest
     */
    public function read(string $folder): Manifest
    {
        if (! is_dir($this->path($folder))) {
            $this->finishSwap($folder);
        }

        $manifest = Manifest::load($this->path($folder));

        if ($manifest->name !== $folder) {
            throw new InvalidManifest("The folder is named {$folder}, but module.json says the module is {$manifest->name}. Rename one to match.");
        }

        return $manifest;
    }

    /**
     * @return list<string> Every name in the modules folder, dot folders too.
     */
    private function entries(): array
    {
        return is_dir($this->path()) ? (scandir($this->path()) ?: []) : [];
    }

    /**
     * Puts a module back whose upgrade was stopped after the old folder was
     * moved aside and before the new one was in place. An upgrade that is
     * still running is between the two for an instant, so it gets a moment.
     */
    private function finishSwap(string $name): void
    {
        $target = $this->path($name);
        $old = $this->replacedPath($name);

        for ($tries = 0; $tries < 10 && ! is_dir($target) && is_dir($old); $tries++) {
            usleep(20_000);
            clearstatcache();
        }

        if (! is_dir($target) && is_dir($old)) {
            @rename($old, $target);
        }
    }

    /**
     * @throws ModuleException
     */
    public function find(string $slug): Manifest
    {
        foreach ($this->discover() as $manifest) {
            if ($manifest instanceof Manifest && $manifest->slug === $slug) {
                return $manifest;
            }
        }

        throw new ModuleException("There's no module \"{$slug}\" on this install.");
    }

    /**
     * Whether the module is one that came with StarSystem.
     */
    public function ships(Manifest $manifest): bool
    {
        return $manifest->bundled && (self::SHIPPED[$manifest->slug] ?? null) === $manifest->name;
    }

    /**
     * A shipped module was tested with the release it came in, so what it
     * requires never switches it off after an update.
     */
    public function isCompatible(Manifest $manifest): bool
    {
        return $this->ships($manifest) || VersionConstraint::satisfies($this->coreVersion(), $manifest->requires);
    }

    public function incompatibility(Manifest $manifest): string
    {
        return "{$manifest->name} {$manifest->version} needs StarSystem {$manifest->requires}, and this is {$this->coreVersion()}.";
    }

    /**
     * Checks the module can load, runs its migrations and switches it on.
     * Its provider is registered from the next request.
     *
     * @throws ModuleException
     */
    public function enable(string $slug): Module
    {
        $this->refuseInSafeMode();

        $manifest = $this->find($slug);

        if (! $this->isCompatible($manifest)) {
            throw new ModuleException($this->incompatibility($manifest));
        }

        try {
            $this->autoloader->addModule($manifest);
            $loads = class_exists($manifest->provider);
        } catch (ModuleException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ModuleException("{$manifest->name}'s provider or a library has an error: {$e->getMessage()}", previous: $e);
        }

        if (! $loads) {
            throw new ModuleException($manifest->package === null
                ? "{$manifest->name}'s provider {$manifest->provider} isn't in its src/ folder."
                : "{$manifest->name}'s provider {$manifest->provider} isn't among the classes Composer loads.");
        }

        $this->migrate($manifest);

        $module = Module::firstOrNew(['slug' => $manifest->slug]);
        $module->fill([
            'name' => $manifest->name,
            'version' => $manifest->version,
            'enabled' => true,
            'last_error' => null,
            'last_error_at' => null,
        ]);
        $module->installed_at ??= now()->toImmutable();
        $module->save();

        return $module;
    }

    /**
     * Switches on every module that ships with StarSystem and that this
     * install has never switched on or off. An install that should stay
     * headless turns this off before installing.
     *
     * @return list<string> The slugs it switched on.
     *
     * @throws ModuleException
     */
    public function enableBundled(): array
    {
        // Read with a default, since an update can run with a config cached
        // before the key existed.
        if ($this->container->make(SafeMode::class)->isOn() || ! config('modules.enable_bundled', true)) {
            return [];
        }

        $known = Module::query()->pluck('slug')->all();
        $enabled = [];

        foreach ($this->discover() as $manifest) {
            if (! $manifest instanceof Manifest || ! $manifest->bundled || in_array($manifest->slug, $known, true)) {
                continue;
            }

            // enable() would start the migrator inside the migration that
            // calls this.
            if (is_dir($manifest->migrationsPath())) {
                throw new ModuleException("{$manifest->name} has migrations, which a bundled module can't have.");
            }

            $this->enable($manifest->slug);
            $enabled[] = $manifest->slug;
        }

        return $enabled;
    }

    /**
     * What the person installing chose for the modules that ship with
     * StarSystem. It wins over what the migrations did before they were asked.
     *
     * @throws ModuleException
     */
    public function chooseBundled(bool $on): void
    {
        foreach ($this->discover() as $manifest) {
            if (! $manifest instanceof Manifest || ! $manifest->bundled) {
                continue;
            }

            if (! $on) {
                $this->disable($manifest->slug);
            } elseif (! $this->container->make(SafeMode::class)->isOn()) {
                $this->enable($manifest->slug);
            }
        }
    }

    public function disable(string $slug): void
    {
        Module::query()->where('slug', $slug)->update(['enabled' => false]);
    }

    /**
     * Brings an enabled module's database up to its files after an upgrade,
     * whether uploaded as a zip or copied in over FTP. A module that isn't
     * enabled catches up when it is.
     *
     * @throws ModuleException
     */
    public function applyUpdate(string $slug): void
    {
        $module = Module::query()->where('slug', $slug)->where('enabled', true)->first();

        if ($module === null) {
            return;
        }

        $this->refuseInSafeMode();

        $manifest = $this->find($slug);

        try {
            $this->migrate($manifest);
        } catch (ModuleException $e) {
            $module->update(['enabled' => false, 'last_error' => $e->getMessage(), 'last_error_at' => now()]);

            throw new ModuleException($e->getMessage().' The module was turned off.', previous: $e);
        }

        $module->update(['name' => $manifest->name, 'version' => $manifest->version]);
    }

    /**
     * Removes a module's files and its row. With $deleteData, first rolls
     * back its migrations, which drops its tables.
     *
     * @throws ModuleException
     */
    public function uninstall(string $slug, bool $deleteData): void
    {
        try {
            $manifest = $this->find($slug);
        } catch (ModuleException) {
            // Its folder is already gone; only the row is left to remove.
            $row = Module::query()->where('slug', $slug)->first();

            if ($row !== null) {
                $this->forget($row->slug);
            }

            return;
        }

        if ($manifest->bundled) {
            throw new ModuleException("{$manifest->name} is part of StarSystem, so it can be turned off but not removed.");
        }

        if ($manifest->package !== null) {
            throw new ModuleException("{$manifest->name} was installed with Composer, so remove it with `composer remove {$manifest->package}`.");
        }

        // What it hooked into this request would still look for its classes
        // once their files are gone. Loaded, not enabled, so that safe mode
        // can still remove a broken one.
        if (isset($this->container->make(ModuleLoader::class)->loaded()[$slug])) {
            throw new ModuleException("Turn off {$manifest->name} first, then uninstall it.");
        }

        if ($deleteData && is_dir($manifest->migrationsPath())) {
            // Rolling back runs the module's own migration code.
            $this->refuseInSafeMode();

            try {
                // A down() may use the module's own classes, which aren't
                // loaded while it is switched off.
                $this->autoloader->addModule($manifest);
                $this->migrator()->reset([$manifest->migrationsPath()]);
            } catch (Throwable $e) {
                throw new ModuleException("{$manifest->name}'s data couldn't be removed, so it's still installed: {$e->getMessage()}", previous: $e);
            }
        }

        $this->forget($manifest->slug);

        $this->autoloader->removeModule($manifest);

        // An old copy that an upgrade left behind goes first. Without the
        // module's folder it would be put back as a stopped upgrade.
        $old = $this->replacedPath($manifest->name);

        if (is_dir($old) && ! $this->deleteFolder($old)) {
            throw new ModuleException("{$manifest->name} was turned off, but an old copy of it couldn't be deleted. Delete modules/.old-{$manifest->name} and modules/{$manifest->name} over FTP.");
        }

        if (! $this->deleteFolder($manifest->path)) {
            throw new ModuleException("{$manifest->name} was turned off, but its folder couldn't be deleted. Delete modules/{$manifest->name} over FTP.");
        }
    }

    /**
     * Removes what the database holds about a removed module, so installing it
     * again brings back nothing nobody looked at again: its row, and on every
     * site the tools keys were allowed and the abilities roles held. A module
     * that is only switched off keeps both. Pass the slug of a row or a
     * manifest, not what a request sent, since it goes into a LIKE.
     */
    private function forget(string $slug): void
    {
        DB::transaction(function () use ($slug) {
            Module::query()->where('slug', $slug)->delete();
            DB::table('ss_api_key_tools')->where('module', $slug)->delete();

            // A module's abilities are "slug.name" and are never held for one
            // model. One that adds none may be named like an area of
            // StarSystem's own, whose abilities stay.
            if (! in_array($slug, Ability::areas(), true)) {
                DB::table('ss_role_abilities')->where('ability', 'like', "{$slug}.%")->delete();
            }
        });
    }

    /**
     * Whether the folder is gone afterwards. deleteDirectory() says yes even
     * when something stayed, so the folder is looked for. It doesn't follow
     * symlinks, so a link inside can't take files outside it along.
     */
    private function deleteFolder(string $folder): bool
    {
        File::deleteDirectory($folder);
        clearstatcache();

        return ! is_dir($folder);
    }

    public function dismissError(string $slug): void
    {
        Module::query()->where('slug', $slug)->update(['last_error' => null, 'last_error_at' => null]);
    }

    /**
     * Everything the admin's module list shows: every module Composer
     * installed, every folder in modules/, and every module the database
     * knows whose files are gone.
     *
     * @return list<array{slug: string|null, name: string, version: string|null, installedVersion: string|null, description: string, author: string, requires: string|null, bundled: bool, package: string|null, enabled: bool, updatePending: bool, problem: string|null, notices: list<string>, lastError: string|null, lastErrorAt: string|null}>
     */
    public function overview(): array
    {
        $rows = Module::query()->get()->keyBy('slug');
        $list = [];
        $modules = $this->discover();
        $unused = array_diff_key($this->folders(), $modules);
        $shared = (new SharedLibraries)->notices(array_values(array_filter($modules, fn (Manifest|InvalidManifest $found) => $found instanceof Manifest)));

        foreach ($modules as $where => $manifest) {
            if ($manifest instanceof InvalidManifest) {
                $list[] = $this->entry(null, $where, null, $manifest->getMessage());

                continue;
            }

            $row = $rows->pull($manifest->slug);

            $notices = [$this->ignoredNotice($manifest->ignored), ...$shared[$manifest->slug] ?? []];

            foreach ($unused as $folder => $copy) {
                if ($copy instanceof Manifest && $copy->slug === $manifest->slug) {
                    $notices[] = $this->unusedNotice($folder, $copy);
                }
            }

            $list[] = $this->entry(
                $manifest,
                $manifest->name,
                $row,
                $this->isCompatible($manifest) ? null : $this->incompatibility($manifest),
                array_values(array_filter($notices)),
            );
        }

        foreach ($rows as $row) {
            $list[] = $this->entry(null, $row->name, $row, "Its files are gone. modules/ has no {$row->name} folder, and Composer has no package with it.");
        }

        return $list;
    }

    /**
     * @param  list<string>  $notices
     * @return array{slug: string|null, name: string, version: string|null, installedVersion: string|null, description: string, author: string, requires: string|null, bundled: bool, package: string|null, enabled: bool, updatePending: bool, problem: string|null, notices: list<string>, lastError: string|null, lastErrorAt: string|null}
     */
    private function entry(?Manifest $manifest, string $name, ?Module $row, ?string $problem, array $notices = []): array
    {
        return [
            'slug' => $manifest->slug ?? $row?->slug,
            'name' => $name,
            'version' => $manifest?->version,
            'installedVersion' => $row?->version,
            'description' => $manifest->description ?? '',
            'author' => $manifest->author ?? '',
            'requires' => $manifest?->requires,
            'bundled' => $manifest->bundled ?? false,
            'package' => $manifest?->package,
            'enabled' => (bool) $row?->enabled,
            'updatePending' => $manifest !== null && $row !== null && $row->enabled && $row->version !== $manifest->version,
            'problem' => $problem,
            'notices' => $notices,
            'lastError' => $row?->last_error,
            'lastErrorAt' => $row?->last_error_at?->toIso8601String(),
        ];
    }

    /**
     * @param  list<string>  $keys
     */
    private function ignoredNotice(array $keys): ?string
    {
        if ($keys === []) {
            return null;
        }

        [$what, $they] = count($keys) === 1 ? ['a key', 'it was'] : ['keys', 'they were'];

        return "module.json has {$what} StarSystem doesn't know, so {$they} ignored: ".implode(', ', $keys).'.';
    }

    /**
     * A copy that ships with StarSystem isn't worth deleting, since the next
     * update brings it back.
     */
    private function unusedNotice(string $folder, Manifest $copy): string
    {
        return "The folder modules/{$folder} holds this module too and isn't used. "
            .($copy->bundled ? 'It is part of StarSystem and can stay.' : 'Delete that folder.');
    }

    /**
     * Runs the module's migrations that haven't run yet.
     *
     * @throws ModuleException
     */
    public function migrate(Manifest $manifest): void
    {
        if (! is_dir($manifest->migrationsPath())) {
            return;
        }

        $this->refuseTakenNames($manifest);

        $migrator = $this->migrator();

        if (! $migrator->repositoryExists()) {
            $migrator->getRepository()->createRepository();
        }

        try {
            $this->tables->during($manifest, fn () => $migrator->run([$manifest->migrationsPath()]));
        } catch (Throwable $e) {
            throw new ModuleException("{$manifest->name}'s migrations failed: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * Laravel records a migration by its file name alone. A name that is in
     * use would be skipped here, and removing this module's data would forget
     * the other's record. A module that was never switched on has recorded
     * nothing, so it holds nobody back.
     *
     * @throws ModuleException
     */
    private function refuseTakenNames(Manifest $manifest): void
    {
        $names = fn (string $folder) => array_map(basename(...), glob($folder.'/*_*.php') ?: []);
        $mine = $names($manifest->migrationsPath());
        $installed = Module::query()->pluck('slug')->all();
        $others = ['StarSystem' => database_path('migrations')];

        foreach ($this->discover() as $other) {
            if ($other instanceof Manifest && $other->slug !== $manifest->slug && in_array($other->slug, $installed, true)) {
                $others[$other->name] = $other->migrationsPath();
            }
        }

        foreach ($others as $owner => $folder) {
            foreach (array_intersect($mine, $names($folder)) as $file) {
                throw new ModuleException("{$manifest->name} can't be turned on, because its migration {$file} has the same name as one of {$owner}. Ask its author to rename it.");
            }
        }
    }

    /**
     * Enabling or updating runs the module's code (its provider loads, its
     * migrations run), which manual safe mode promises not to do.
     *
     * @throws ModuleException
     */
    private function refuseInSafeMode(): void
    {
        if ($this->container->make(SafeMode::class)->isOn()) {
            throw new ModuleException('Safe mode is on, so a module can\'t be turned on or updated, and its data can\'t be removed. Turn safe mode off first.');
        }
    }

    /**
     * Resolved when needed: the manager is built while providers register,
     * before Laravel's deferred migration services can be resolved.
     */
    private function migrator(): Migrator
    {
        return $this->container->make('migrator');
    }
}
