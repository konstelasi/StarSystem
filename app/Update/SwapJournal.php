<?php

namespace App\Update;

/**
 * Says on disk which way a file swap is going, and hooks up the guard that
 * finishes it. A host that kills the swap between two renames leaves a mix
 * of two versions that may not boot, so the guard has to run before the
 * autoloader, from storage/framework/maintenance.php, which
 * public/index.php loads first of all.
 */
final class SwapJournal
{
    /**
     * Copied beside the work folder, where no swap changes them.
     */
    private const GUARD_FILES = ['Files.php', 'UpdateException.php', 'FileSwap.php', 'swap-guard.php'];

    public function __construct(
        private readonly string $root,
        private readonly string $work,
        private readonly string $maintenanceFile,
    ) {}

    public function install(): void
    {
        $guard = $this->work.'/guard';

        if (! is_dir($guard)) {
            mkdir($guard, 0775, true);
        }

        foreach (self::GUARD_FILES as $file) {
            if (! copy(__DIR__.'/'.$file, $guard.'/'.$file)) {
                throw new UpdateException("Couldn't prepare the update's safety net. Check that storage/app can be written to.");
            }
        }

        // For a journal the guard has to write itself.
        $this->write($guard.'/root', $this->root);

        $path = $guard.'/swap-guard.php';
        $hook = var_export($path, true);
        $source = is_file($this->maintenanceFile) ? (string) file_get_contents($this->maintenanceFile) : "<?php\n";

        if (str_contains($source, $hook)) {
            return;
        }

        $open = strpos($source, '<?php');
        $at = $open === false ? 0 : $open + 5;
        $line = "\nif (is_file(\$guard = {$hook})) {\n    require \$guard;\n}\n";

        $this->write($this->maintenanceFile, substr($source, 0, $at).$line.substr($source, $at));
    }

    /**
     * @param  'new'|'old'  $to
     * @param  list<string>  $units
     * @param  list<string>  $added
     */
    public function open(string $to, array $units, array $added): void
    {
        $this->write($this->work.'/swap.json', (string) json_encode([
            'to' => $to,
            'root' => $this->root,
            'units' => $units,
            'added' => $added,
        ], JSON_UNESCAPED_SLASHES));
    }

    public function close(): void
    {
        @unlink($this->work.'/swap.json');
    }

    private function write(string $path, string $content): void
    {
        if (file_put_contents($path.'.tmp', $content) !== strlen($content) || ! rename($path.'.tmp', $path)) {
            throw new UpdateException("Couldn't write [".basename($path).']. Check that the storage folder can be written to and the disk isn\'t full.');
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }
}
