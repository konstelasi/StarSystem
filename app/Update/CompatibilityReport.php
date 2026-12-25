<?php

namespace App\Update;

use App\Models\Module;
use App\Models\Site;
use App\Modules\Manifest;
use App\Modules\ModuleManager;
use App\Modules\VersionConstraint;
use App\Themes\InvalidThemeManifest;
use App\Themes\ThemeManifest;

/**
 * The installed modules and themes that don't accept a version of
 * StarSystem, with what an update to it does to each. Left out are the ones
 * the update replaces, and the modules Composer installed, which stop this
 * updater altogether.
 */
final class CompatibilityReport
{
    public function __construct(
        private readonly string $root,
        private readonly ModuleManager $modules,
    ) {}

    /**
     * @param  bool  $updatesItself  False when the update has to be done with Composer.
     * @return list<array{kind: 'module'|'theme', folder: string, name: string, version: string, requires: string, effect: string}>
     */
    public function for(string $version, bool $updatesItself = true): array
    {
        // A pre-release counts as the version it leads to, as it does once
        // installed.
        $version = (string) preg_replace('/-.*$/', '', $version);

        if (! VersionConstraint::isVersion($version)) {
            return [];
        }

        return [...$this->modulesRefusing($version), ...$this->themesRefusing($version, $updatesItself)];
    }

    /**
     * @return list<array{kind: 'module', folder: string, name: string, version: string, requires: string, effect: string}>
     */
    private function modulesRefusing(string $version): array
    {
        $enabled = Module::query()->where('enabled', true)->pluck('slug')->all();
        $found = [];

        foreach ($this->modules->discover() as $manifest) {
            if (! $manifest instanceof Manifest
                || $manifest->package !== null
                || $this->modules->ships($manifest)
                || VersionConstraint::satisfies($version, $manifest->requires)) {
                continue;
            }

            $found[] = [
                'kind' => 'module',
                'folder' => $manifest->name,
                'name' => $manifest->name,
                'version' => $manifest->version,
                'requires' => $manifest->requires,
                'effect' => in_array($manifest->slug, $enabled, true)
                    ? "The update switches it off and keeps its data. You can switch it on again once you add a version of it that accepts {$version}."
                    : "It is off now, and it can't be switched on after the update until you add a version of it that accepts {$version}.",
            ];
        }

        return $found;
    }

    /**
     * @return list<array{kind: 'theme', folder: string, name: string, version: string, requires: string, effect: string}>
     */
    private function themesRefusing(string $version, bool $updatesItself): array
    {
        $path = rtrim(config()->string('starsystem.themes.path'), '/\\');
        $default = config()->string('starsystem.themes.default');
        // Only the themes folder inside the install is one an update writes to.
        $inside = is_dir($path) && realpath($path) === realpath($this->root.'/themes');
        $shipped = json_decode((string) @file_get_contents($this->root.'/'.OwnerFiles::MANIFEST), true);
        $found = [];

        foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $folder) {
            $directory = $path.DIRECTORY_SEPARATOR.$folder;

            if (! ThemeManifest::isFolderName($folder) || ! is_dir($directory)) {
                continue;
            }

            try {
                $manifest = ThemeManifest::load($directory);
            } catch (InvalidThemeManifest) {
                continue;
            }

            if (VersionConstraint::satisfies($version, $manifest->requires)) {
                continue;
            }

            // A shipped theme nobody changed is replaced by the release's.
            $recorded = is_array($shipped) ? ($shipped["themes/{$folder}"] ?? null) : null;

            if ($inside && $recorded === OwnerFiles::fingerprint($directory)) {
                continue;
            }

            $found[] = [
                'kind' => 'theme',
                // Two copies of a theme can carry the same name.
                'folder' => $folder,
                'name' => $manifest->name,
                'version' => $manifest->version,
                'requires' => $manifest->requires,
                'effect' => match (true) {
                    $folder === $default && $inside && $updatesItself => 'This is your changed copy of the default theme. The update moves it aside and uses the new default theme.',
                    $folder === $default => "This is the default theme. Sites that show it can't show pages on a version it doesn't accept, so add a version of it that accepts {$version} before you update.",
                    Site::query()->where('theme', $folder)->exists() => "Sites that chose it show the default theme after the update, until you add a version of it that accepts {$version}.",
                    default => "No site uses it. It can't be chosen after the update until you add a version of it that accepts {$version}.",
                },
            ];
        }

        return $found;
    }
}
