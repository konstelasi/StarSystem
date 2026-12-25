<?php

namespace App\Modules;

/**
 * The modules Composer installed, found by their package type in the list
 * Composer writes into vendor/. Each one's folder in vendor/ holds the same
 * module.json as a folder in modules/ does.
 */
final class ComposerModules
{
    public const TYPE = 'starsystem-module';

    public function __construct(private readonly string $installedFile) {}

    /**
     * @return array<string, string> Folders, by package name.
     */
    public function folders(): array
    {
        $installed = is_file($this->installedFile) ? require $this->installedFile : [];
        $folders = [];

        foreach ($installed['versions'] ?? [] as $package => $about) {
            // A package that another one replaces is listed without a folder.
            if (($about['type'] ?? null) === self::TYPE && is_string($about['install_path'] ?? null)) {
                $folders[$package] = realpath($about['install_path']) ?: $about['install_path'];
            }
        }

        ksort($folders);

        return $folders;
    }
}
