<?php

namespace App\Security;

/**
 * The file an install owner puts on the host to prove they control it. It
 * lives in storage/app, which the web server never serves.
 */
class RecoveryFile
{
    public const NAME = 'owner-recovery.txt';

    /**
     * Far more than the value needs, so a large file is never read.
     */
    private const MAX_BYTES = 1024;

    public function __construct(private readonly ?string $folder = null) {}

    public function path(): string
    {
        return ($this->folder ?? storage_path('app')).'/'.self::NAME;
    }

    /**
     * Whether the file holds $value and nothing else but spaces and line
     * ends. A byte order mark is forgiven, since some editors add one.
     */
    public function holds(string $value): bool
    {
        $path = $this->path();

        clearstatcache(true, $path);

        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            return false;
        }

        $contents = (string) @file_get_contents($path);
        $contents = str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents;

        return hash_equals($value, trim($contents));
    }

    /**
     * @return bool whether the file is gone
     */
    public function delete(): bool
    {
        @unlink($this->path());

        clearstatcache(true, $this->path());

        return ! is_file($this->path());
    }
}
