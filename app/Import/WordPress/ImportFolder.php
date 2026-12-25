<?php

namespace App\Import\WordPress;

use App\Sites\CurrentSite;
use Illuminate\Support\Facades\File;

/**
 * Where a site's export files wait to be read, outside the web root. A file
 * too large to upload is put here over FTP or the host's file manager.
 */
final class ImportFolder
{
    public function __construct(private readonly CurrentSite $site) {}

    public function path(): string
    {
        $path = storage_path('app/imports/'.$this->site->tenantId());
        File::ensureDirectoryExists($path);

        return $path;
    }

    /** The folder as it is written from the application's own folder. */
    public function shown(): string
    {
        return 'storage/app/imports/'.$this->site->tenantId();
    }

    /**
     * The export files a person has put there, without the uploaded copies.
     *
     * @return list<array{name: string, size: int}>
     */
    public function placed(): array
    {
        $files = [];

        foreach (glob($this->path().'/*.{xml,XML}', GLOB_BRACE) ?: glob($this->path().'/*.xml') ?: [] as $file) {
            if (! str_starts_with(basename($file), 'upload-')) {
                $files[] = ['name' => basename($file), 'size' => (int) filesize($file)];
            }
        }

        return $files;
    }
}
