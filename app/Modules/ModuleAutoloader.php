<?php

namespace App\Modules;

use Composer\Autoload\ClassLoader;

/**
 * PSR-4 class loading for modules, without Composer. Consumers install
 * modules by uploading a zip on hosts where Composer can't run, so the
 * vendor autoloader never learns about them. Each module maps its
 * manifest's namespace to its src/ folder here instead.
 *
 * The libraries a module carries load from its own vendor/autoload.php.
 * Composer puts a new autoloader in front of the others, which would let a
 * module replace a library StarSystem uses, so it is moved to the end.
 */
class ModuleAutoloader
{
    /** @var array<string, string> Namespace prefix (with trailing \) => directory. */
    private array $prefixes = [];

    /** @var array<string, list<callable>> Autoloaders of the modules' own libraries, by module folder. */
    private array $libraries = [];

    private bool $registered = false;

    /**
     * Makes a module's classes and its libraries loadable. Composer already
     * did for a module it installed.
     *
     * @throws ModuleException
     */
    public function addModule(Manifest $module): void
    {
        if ($module->package !== null) {
            return;
        }

        $this->add($module->namespace, $module->sourcePath());
        $this->addLibraries($module);
    }

    public function removeModule(Manifest $module): void
    {
        if ($module->package !== null) {
            return;
        }

        $this->remove($module->namespace);

        foreach ($this->libraries[$module->path] ?? [] as $autoloader) {
            $this->takeOff($autoloader);
        }
    }

    public function add(string $namespace, string $directory): void
    {
        $this->prefixes[trim($namespace, '\\').'\\'] = rtrim($directory, '/\\');

        // Longest prefix first, so a module can't shadow a deeper namespace
        // that belongs to another one.
        uksort($this->prefixes, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        if (! $this->registered) {
            spl_autoload_register([$this, 'load']);
            $this->registered = true;
        }
    }

    public function remove(string $namespace): void
    {
        unset($this->prefixes[trim($namespace, '\\').'\\']);
    }

    public function load(string $class): void
    {
        foreach ($this->prefixes as $prefix => $directory) {
            if (! str_starts_with($class, $prefix)) {
                continue;
            }

            $file = $directory.DIRECTORY_SEPARATOR.str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))).'.php';

            if (is_file($file)) {
                require $file;

                return;
            }
        }
    }

    public function unregister(): void
    {
        if ($this->registered) {
            spl_autoload_unregister([$this, 'load']);
            $this->registered = false;
        }

        array_map($this->takeOff(...), array_merge(...array_values($this->libraries)));
        $this->libraries = [];
    }

    /**
     * @throws ModuleException
     */
    private function addLibraries(Manifest $module): void
    {
        $file = $module->librariesPath().DIRECTORY_SEPARATOR.'autoload.php';

        // The file makes its autoloader once, whatever happens to it later.
        if (isset($this->libraries[$module->path])) {
            array_map($this->putLast(...), $this->libraries[$module->path]);

            return;
        }

        if (! is_file($file)) {
            return;
        }

        // Declaring a class twice ends the request, and nothing can catch it.
        if (preg_match('/ComposerAutoloaderInit\w+/', (string) file_get_contents($file), $class) && class_exists($class[0], false)) {
            throw new ModuleException("{$module->name}'s vendor/autoload.php has the same name as another one that is loaded. Build the module with an \"autoloader-suffix\" of its own in composer.json.");
        }

        $files = $this->holdFiles($module);
        $before = spl_autoload_functions();

        try {
            require $file;
        } finally {
            $added = array_values(array_filter(spl_autoload_functions(), fn (callable $autoloader) => ! in_array($autoloader, $before, true)));

            array_map($this->putLast(...), $added);
            $this->libraries[$module->path] = $added;

            foreach (array_keys($files) as $id) {
                unset($GLOBALS['__composer_autoload_files'][$id]);
            }
        }

        foreach ($files as $id => $path) {
            $GLOBALS['__composer_autoload_files'][$id] = true;

            (static function () use ($path) {
                require $path;
            })();
        }
    }

    /**
     * Some libraries have files that run as soon as the autoloader is made.
     * These would look up classes in the module's copies first, so they are
     * marked as loaded and run after the autoloader has moved to the end.
     *
     * @return array<string, string> The files StarSystem hasn't run itself, by Composer's id for each.
     */
    private function holdFiles(Manifest $module): array
    {
        $list = $module->librariesPath().DIRECTORY_SEPARATOR.'composer'.DIRECTORY_SEPARATOR.'autoload_files.php';
        $files = is_file($list) ? array_diff_key(require $list, array_filter($GLOBALS['__composer_autoload_files'] ?? [])) : [];

        foreach (array_keys($files) as $id) {
            $GLOBALS['__composer_autoload_files'][$id] = true;
        }

        return $files;
    }

    private function putLast(callable $autoloader): void
    {
        $this->takeOff($autoloader);

        if (is_array($autoloader) && $autoloader[0] instanceof ClassLoader) {
            $autoloader[0]->register();
        } else {
            spl_autoload_register($autoloader);
        }
    }

    private function takeOff(callable $autoloader): void
    {
        if (is_array($autoloader) && $autoloader[0] instanceof ClassLoader) {
            $autoloader[0]->unregister();
        } else {
            spl_autoload_unregister($autoloader);
        }
    }
}
