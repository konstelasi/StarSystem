<?php

namespace Tests\Concerns;

use App\Models\Module;
use App\Modules\ComposerModules;
use App\Modules\ModuleAutoloader;
use App\Modules\ModuleLoader;
use App\Modules\ModuleManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Module tests work in a temporary modules folder, never the real one,
 * with copies of the modules in tests/Fixtures/modules.
 */
trait InteractsWithModules
{
    protected string $modulesPath;

    protected function useTemporaryModulesFolder(): void
    {
        $this->modulesPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'starsystem-modules-'.Str::random(10);
        File::ensureDirectoryExists($this->modulesPath);
        config(['modules.path' => $this->modulesPath]);

        $this->beforeApplicationDestroyed(fn () => $this->cleanUpModules());
    }

    /**
     * Copies a fixture module in. Its migrations stay behind unless asked
     * for: they're DDL, which MySQL commits on the spot, so they escape
     * RefreshDatabase's transaction and need cleaning up by hand.
     */
    protected function addFixtureModule(string $name, bool $withMigrations = false): string
    {
        $path = $this->modulesPath.DIRECTORY_SEPARATOR.$name;
        File::copyDirectory(base_path("tests/Fixtures/modules/{$name}"), $path);

        if (! $withMigrations) {
            File::deleteDirectory($path.DIRECTORY_SEPARATOR.'database');
        }

        return $path;
    }

    /**
     * Gives a module a vendor folder with one library, laid out as Composer
     * lays it out.
     *
     * @param  array<string, string>  $namespaces  Folders in the library, by namespace.
     * @param  array<string, string>  $sources  File contents, by path in the library.
     * @param  list<string>  $run  Files of the library that run with the autoloader.
     */
    protected function addLibrary(string $module, string $library, array $namespaces, array $sources, array $run = [], string $suffix = ''): void
    {
        $vendor = $this->modulesPath.DIRECTORY_SEPARATOR.$module.'/vendor';
        $class = 'ComposerAutoloaderInit'.($suffix ?: Str::random(20));
        $prefixes = var_export(array_map(fn (string $folder) => ["{$vendor}/{$library}/{$folder}"], $namespaces), true);
        $files = [];

        foreach ($run as $file) {
            $files[md5($library.$file.$vendor)] = "{$vendor}/{$library}/{$file}";
        }

        $sources = [
            ...array_combine(array_map(fn (string $path) => "{$library}/{$path}", array_keys($sources)), $sources),
            'autoload.php' => "<?php require_once __DIR__.'/composer/autoload_real.php'; return {$class}::getLoader();",
            'composer/autoload_files.php' => '<?php return '.var_export($files, true).';',
            'composer/installed.json' => (string) json_encode(['packages' => [['name' => $library, 'autoload' => ['psr-4' => $namespaces]]]]),
            'composer/autoload_real.php' => <<<PHP
                <?php

                class {$class}
                {
                    private static \$loader;

                    public static function getLoader()
                    {
                        if (null !== self::\$loader) {
                            return self::\$loader;
                        }

                        self::\$loader = \$loader = new \Composer\Autoload\ClassLoader(dirname(__DIR__));
                        foreach ({$prefixes} as \$prefix => \$folders) {
                            \$loader->setPsr4(\$prefix, \$folders);
                        }
                        \$loader->register(true);

                        foreach (require __DIR__.'/autoload_files.php' as \$id => \$file) {
                            if (empty(\$GLOBALS['__composer_autoload_files'][\$id])) {
                                \$GLOBALS['__composer_autoload_files'][\$id] = true;
                                require \$file;
                            }
                        }

                        return \$loader;
                    }
                }
                PHP,
        ];

        foreach ($sources as $path => $contents) {
            File::ensureDirectoryExists(dirname("{$vendor}/{$path}"));
            File::put("{$vendor}/{$path}", $contents);
        }
    }

    /**
     * Copies a fixture module into a vendor folder of its own and lists it as
     * Composer would, by package name and fixture name. The classes load
     * from there, as they do from Composer's autoloader.
     *
     * @param  array<string, string>  $modules
     */
    protected function installWithComposer(array $modules): string
    {
        $vendor = $this->modulesPath.DIRECTORY_SEPARATOR.'.vendor';
        $versions = ['acme/library' => ['type' => 'library', 'install_path' => $vendor.'/acme/library'], 'acme/replaced' => ['dev_requirement' => false]];

        foreach ($modules as $package => $fixture) {
            File::copyDirectory(base_path("tests/Fixtures/modules/{$fixture}"), "{$vendor}/{$package}");
            File::deleteDirectory("{$vendor}/{$package}/database");
            $versions[$package] = ['type' => 'starsystem-module', 'install_path' => "{$vendor}/composer/../{$package}"];
            $this->app->make(ModuleAutoloader::class)->add("Modules\\{$fixture}", "{$vendor}/{$package}/src");
        }

        File::ensureDirectoryExists($vendor.'/composer');
        File::put($vendor.'/composer/installed.php', '<?php return '.var_export(['versions' => $versions], true).';');

        $this->app->instance(ComposerModules::class, new ComposerModules($vendor.'/composer/installed.php'));
        $this->app->forgetInstance(ModuleManager::class);

        return $vendor;
    }

    /**
     * The address StarSystem gives a file in a fixture module's dist folder.
     */
    protected function assetUrl(string $module, string $file, string $version): string
    {
        $path = "{$this->modulesPath}/{$module}/dist/{$file}";

        return url('_modules/'.strtolower($module).'/'.$file).'?v='.$version.'-'.hash('xxh32', filemtime($path).'.'.filesize($path));
    }

    /**
     * Loads enabled modules the way the next request would.
     */
    protected function bootModules(): ModuleLoader
    {
        $this->app->forgetInstance(ModuleLoader::class);
        $loader = $this->app->make(ModuleLoader::class);
        $loader->registerEnabled();
        $loader->bootLoaded();

        return $loader;
    }

    private function cleanUpModules(): void
    {
        foreach (glob($this->modulesPath.'/*/database/migrations') ?: [] as $migrations) {
            $this->app->make('migrator')->reset([$migrations]);
            Module::query()->delete();
        }

        $this->app->make(ModuleAutoloader::class)->unregister();
        File::deleteDirectory($this->modulesPath);
    }
}
