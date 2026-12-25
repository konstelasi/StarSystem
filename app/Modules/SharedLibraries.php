<?php

namespace App\Modules;

/**
 * Finds libraries that two modules in modules/ both carry. PHP holds one
 * class of a name, so the module that loads first decides which copy both
 * of them use. A zip built with a namespace of its own for each library
 * avoids that, and such a copy isn't reported.
 *
 * It reads the list Composer leaves in the module's vendor folder as JSON,
 * so no PHP of a module that is switched off runs.
 */
final class SharedLibraries
{
    /** A list larger than this isn't read, since it is held in memory. */
    private const LIST_BYTES = 5 * 1024 * 1024;

    /**
     * @param  list<Manifest>  $modules
     * @return array<string, list<string>> What to tell the owner, by module slug.
     */
    public function notices(array $modules): array
    {
        $libraries = [];
        $notices = [];

        foreach ($modules as $module) {
            $libraries[$module->slug] = $module->package === null ? $this->libraries($module) : [];
        }

        foreach ($modules as $at => $one) {
            foreach (array_slice($modules, $at + 1) as $other) {
                $shared = $this->shared($libraries[$one->slug], $libraries[$other->slug]);

                if ($shared === []) {
                    continue;
                }

                $what = (count($shared) === 1 ? 'the library ' : 'the libraries ').collect($shared)->join(', ', ' and ');
                $notice = "{$one->name} and {$other->name} both carry {$what}. PHP can hold only one copy, so the module that loads first decides which one they use.";

                $notices[$one->slug][] = $notice;
                $notices[$other->slug][] = $notice;
            }
        }

        return $notices;
    }

    /**
     * A library without namespaces can only be told by its name.
     *
     * @param  array<string, list<string>>  $one
     * @param  array<string, list<string>>  $other
     * @return list<string>
     */
    private function shared(array $one, array $other): array
    {
        return array_keys(array_filter(
            array_intersect_key($one, $other),
            fn (array $namespaces, string $name) => array_intersect($namespaces, $other[$name]) !== [] || ($namespaces === [] && $other[$name] === []),
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * @return array<string, list<string>> The namespaces of each library, by its package name.
     */
    private function libraries(Manifest $module): array
    {
        $file = $module->librariesPath().DIRECTORY_SEPARATOR.'composer'.DIRECTORY_SEPARATOR.'installed.json';

        if (! is_file($file) || filesize($file) > self::LIST_BYTES) {
            return [];
        }

        $list = json_decode((string) file_get_contents($file), true);
        $packages = is_array($list) ? ($list['packages'] ?? []) : [];
        $libraries = [];

        foreach (is_array($packages) ? $packages : [] as $package) {
            if (! is_array($package) || ! is_string($package['name'] ?? null)) {
                continue;
            }

            $autoload = is_array($package['autoload'] ?? null) ? $package['autoload'] : [];
            $namespaces = [];

            foreach (['psr-4', 'psr-0'] as $kind) {
                foreach (array_keys(is_array($autoload[$kind] ?? null) ? $autoload[$kind] : []) as $namespace) {
                    $namespaces[] = strtolower(trim((string) $namespace, '\\'));
                }
            }

            $libraries[$package['name']] = $namespaces;
        }

        return $libraries;
    }
}
