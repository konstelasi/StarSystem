<?php

namespace App\Modules;

use App\Models\Module;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Installs or upgrades a module from an uploaded zip.
 *
 * The zip comes from a browser, so every entry is checked before anything
 * is written, and nothing is written outside a staging folder until the
 * whole zip has passed:
 * - no absolute paths, drive letters or `..` segments (zip-slip), no
 *   symlinks, no names Windows reads as another name, and every file inside
 *   the zip's one top-level folder;
 * - no two files that land on the same path, since the module.json that was
 *   checked has to be the one that is written;
 * - hidden files (.htaccess, .user.ini), other files a server takes
 *   settings from and macOS __MACOSX clutter are left out;
 * - limits on the number of files and folders, the length of a path and the
 *   unpacked size, checked while writing too, since a zip can lie about
 *   sizes;
 * - a valid module.json that fits this StarSystem version.
 *
 * ZipArchive::extractTo() isn't used: each file is written by hand to a
 * path built from checked segments. Entries become plain files, never
 * links, whatever the zip says.
 *
 * A module whose folder already exists is only replaced by a newer version
 * of the same module, and one that ships with StarSystem never is. The new
 * files are staged in full, then swapped in with renames. When the host
 * stops the request between the two renames, ModuleManager puts the old
 * folder back the next time it looks for the module.
 */
class ZipInstaller
{
    /** Files a web server or PHP may take settings from, besides hidden ones. */
    private const SERVER_FILES = ['web.config', 'php.ini'];

    /** A module.json is read into memory before its size is known to be true. */
    private const MANIFEST_BYTES = 256 * 1024;

    private const PATH_LENGTH = 255;

    public function __construct(
        private readonly ModuleManager $modules,
        private readonly SafeMode $safeMode,
    ) {}

    public static function supported(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /**
     * @return array{manifest: Manifest, upgradedFrom: string|null}
     *
     * @throws ModuleException
     */
    public function install(string $zipPath): array
    {
        if (! self::supported()) {
            throw new ModuleException("This server's PHP has no zip support. Unzip the module and upload its folder into modules/ over FTP instead.");
        }

        $lock = Cache::lock('module-install', 300);

        if (! $lock->get()) {
            throw new ModuleException('Another module is being installed right now. Try again in a moment.');
        }

        try {
            return $this->installLocked($zipPath);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{manifest: Manifest, upgradedFrom: string|null}
     *
     * @throws ModuleException
     */
    private function installLocked(string $zipPath): array
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new ModuleException("That file isn't a zip file.");
        }

        try {
            $files = $this->entries($zip);
            $manifest = $this->manifest($zip, $files);
            $previous = $this->checkTarget($manifest);

            // A module whose folder was deleted over FTP may still be on in
            // the database, and a new one starts off.
            if ($previous === null) {
                Module::query()->where('slug', $manifest->slug)->update(['enabled' => false]);
            }

            $this->write($zip, $files, $manifest);
        } finally {
            $zip->close();
        }

        $manifest = $this->modules->read($manifest->name);

        // In safe mode the upgrade waits, shown as ready in the module list.
        if ($previous !== null && ! $this->safeMode->isOn()) {
            $this->modules->applyUpdate($manifest->slug);
        }

        return ['manifest' => $manifest, 'upgradedFrom' => $previous];
    }

    /**
     * Checks every entry and returns the files to extract, as index => path
     * inside the zip's top-level folder.
     *
     * @return array<int, string>
     */
    private function entries(ZipArchive $zip): array
    {
        if ($zip->numFiles === 0) {
            throw new ModuleException('The zip is empty.');
        }

        if ($zip->numFiles > config()->integer('modules.max_files')) {
            throw new ModuleException('The zip has more than '.config()->integer('modules.max_files').' files.');
        }

        $top = null;
        $files = [];
        $taken = [];
        $folders = [];
        $size = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);

            if ($stat === false) {
                throw new ModuleException("The zip is damaged: entry {$i} can't be read.");
            }

            $name = $stat['name'];
            $segments = $this->segments($name);

            if ($stat['encryption_method'] !== ZipArchive::EM_NONE) {
                throw new ModuleException('The zip is protected with a password. Make one without a password and upload that.');
            }

            if ($this->isSymlink($zip, $i)) {
                throw new ModuleException("The zip contains a symbolic link ({$name}). Modules can't contain links.");
            }

            if ($this->isLeftOut($segments)) {
                continue;
            }

            $top ??= $segments[0];
            $isDirectory = str_ends_with(str_replace('\\', '/', $name), '/');

            if ($segments[0] !== $top || (count($segments) === 1 && ! $isDirectory)) {
                throw new ModuleException("Everything in the zip must be inside one module folder, but {$name} is outside {$top}/.");
            }

            $size += (int) $stat['size'];

            if ($size > $this->maxBytes()) {
                throw new ModuleException('The module is larger than '.config()->integer('modules.max_unpacked_mb').' MB unpacked.');
            }

            if ($isDirectory) {
                continue;
            }

            $path = implode('/', array_slice($segments, 1));

            // Windows and macOS see one name whatever its case.
            if (isset($taken[mb_strtolower($path)])) {
                throw new ModuleException("The zip contains {$path} more than once.");
            }

            $files[$i] = $path;
            $taken[mb_strtolower($path)] = true;

            for ($folder = dirname(mb_strtolower($path)); $folder !== '.' && ! isset($folders[$folder]); $folder = dirname($folder)) {
                $folders[$folder] = true;
            }
        }

        if ($top === null) {
            throw new ModuleException('The zip has no module folder in it.');
        }

        if (count($folders) > config()->integer('modules.max_files')) {
            throw new ModuleException('The zip has more than '.config()->integer('modules.max_files').' folders.');
        }

        foreach ($files as $path) {
            if (isset($folders[mb_strtolower($path)])) {
                throw new ModuleException("The zip contains {$path} both as a file and as a folder.");
            }
        }

        return $files;
    }

    /**
     * Files that could change how the server treats a folder, which a module
     * has no business shipping, and clutter from the macOS zip tool.
     *
     * @param  list<string>  $segments
     */
    private function isLeftOut(array $segments): bool
    {
        return $segments[0] === '__MACOSX'
            || in_array(strtolower($segments[count($segments) - 1]), self::SERVER_FILES, true)
            || collect($segments)->contains(fn (string $segment) => str_starts_with($segment, '.'));
    }

    /**
     * An entry's path as checked segments.
     *
     * @return list<string>
     */
    private function segments(string $name): array
    {
        if (! preg_match('/^[^\x00-\x1F\x7F]+$/Du', $name)) {
            throw new ModuleException('The zip contains a file with an unreadable name.');
        }

        if (strlen($name) > self::PATH_LENGTH) {
            throw new ModuleException('The zip contains a path longer than '.self::PATH_LENGTH.' characters, starting with '.Str::limit($name, 80).'.');
        }

        $path = str_replace('\\', '/', $name);

        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path)) {
            throw new ModuleException("The zip contains an absolute path ({$name}). Files must stay inside the module folder.");
        }

        $segments = explode('/', rtrim($path, '/'));

        foreach ($segments as $segment) {
            if ($segment === '..' || $segment === '.' || $segment === '') {
                throw new ModuleException("The zip contains a path that leads outside the module folder ({$name}).");
            }

            // Windows drops a dot or a space at the end of a name and reads
            // what follows a colon as a hidden stream of the file before it.
            if (preg_match('/[<>:"|?*]|[. ]$/D', $segment)) {
                throw new ModuleException("The zip contains a file name that doesn't work on every server ({$name}).");
            }
        }

        return $segments;
    }

    /**
     * Zips made on Linux and macOS keep the file mode in the upper 16 bits of
     * the external attributes, where S_IFLNK marks a symlink. Others leave
     * those bits at zero.
     */
    private function isSymlink(ZipArchive $zip, int $index): bool
    {
        $system = 0;
        $attributes = 0;

        return $zip->getExternalAttributesIndex($index, $system, $attributes)
            && (($attributes >> 16) & 0xF000) === 0xA000;
    }

    /**
     * @param  array<int, string>  $files
     */
    private function manifest(ZipArchive $zip, array $files): Manifest
    {
        $index = array_search(Manifest::FILE, $files, true);

        if ($index === false) {
            throw new ModuleException('The zip has no '.Manifest::FILE.' at the top of its module folder.');
        }

        $json = @$zip->getFromIndex($index, self::MANIFEST_BYTES + 1);

        if ($json === false) {
            throw $this->damaged(Manifest::FILE);
        }

        if (strlen($json) > self::MANIFEST_BYTES) {
            throw new ModuleException("The zip's module.json is larger than ".(self::MANIFEST_BYTES / 1024).' KB.');
        }

        try {
            $manifest = Manifest::fromJson($json, $this->modules->path('_'));
        } catch (InvalidManifest $e) {
            throw new InvalidManifest("The zip's module.json can't be used: {$e->getMessage()}", previous: $e);
        }

        if (! $this->modules->isCompatible($manifest)) {
            throw new ModuleException($this->modules->incompatibility($manifest));
        }

        return $manifest;
    }

    /**
     * Refuses to overwrite anything but an older copy of the same module.
     *
     * @return string|null The version being upgraded from.
     */
    private function checkTarget(Manifest $manifest): ?string
    {
        // A bundled module can't be removed, so a zip may not call itself one.
        if ($manifest->bundled) {
            throw new ModuleException('The zip\'s module.json says "bundled", which only a module that ships with StarSystem can say.');
        }

        foreach ($this->modules->discover() as $folder => $existing) {
            if ($existing instanceof Manifest && $existing->slug === $manifest->slug && $existing->package !== null) {
                throw new ModuleException("{$existing->name} was installed with Composer, so update it with `composer update {$existing->package}`.");
            }

            if ($existing instanceof Manifest && $existing->slug === $manifest->slug && $folder !== $manifest->name) {
                throw new ModuleException("The module {$manifest->slug} is already installed in the {$folder} folder.");
            }

            // Its classes would load in place of the other module's.
            if ($existing instanceof Manifest && $folder !== $manifest->name && strcasecmp($existing->namespace, $manifest->namespace) === 0) {
                throw new ModuleException("The namespace {$manifest->namespace} is already used by the module {$existing->name}.");
            }
        }

        if (! file_exists($this->modules->path($manifest->name))) {
            return null;
        }

        try {
            $existing = $this->modules->read($manifest->name);
        } catch (InvalidManifest) {
            throw new ModuleException("A folder named {$manifest->name} is already in modules/ and isn't a working module. Remove it over FTP first.");
        }

        if ($existing->slug !== $manifest->slug) {
            throw new ModuleException("The {$manifest->name} folder already holds a different module, {$existing->slug}.");
        }

        // An update of StarSystem would put its own copy back.
        if ($existing->bundled) {
            throw new ModuleException("{$existing->name} is part of StarSystem and is updated with it, so a zip can't replace it.");
        }

        if (! version_compare($manifest->version, $existing->version, '>')) {
            throw new ModuleException("{$manifest->name} {$existing->version} is already installed. Upload a newer version to upgrade it.");
        }

        return $existing->version;
    }

    /**
     * @param  array<int, string>  $files
     */
    private function write(ZipArchive $zip, array $files, Manifest $manifest): void
    {
        $this->removeStaging();

        $staging = $this->modules->path('.staging-'.Str::random(12));
        $folder = $staging.DIRECTORY_SEPARATOR.$manifest->name;

        try {
            $this->makeFolder($folder);
            $root = (string) realpath($folder);
            $written = 0;

            foreach ($files as $index => $path) {
                $written += $this->extract($zip, $index, $root, $path, $this->maxBytes() - $written);
            }

            $this->swap($root, $manifest->name);
        } finally {
            File::deleteDirectory($staging);
        }
    }

    /**
     * What an install that the host stopped left behind. Installs run one at
     * a time, so none of these is in use.
     */
    private function removeStaging(): void
    {
        foreach (is_dir($this->modules->path()) ? (scandir($this->modules->path()) ?: []) : [] as $folder) {
            if (str_starts_with($folder, '.staging-')) {
                File::deleteDirectory($this->modules->path($folder));
            }
        }
    }

    /**
     * Moves the new folder in place of the old one. The old one is deleted
     * only once the new one is there.
     */
    private function swap(string $new, string $name): void
    {
        $target = $this->modules->path($name);
        $old = $this->modules->replacedPath($name);

        if (! is_dir($target)) {
            $this->move($new, $target);
            // A module removed and uploaded again has files at the same paths.
            $this->forgetCompiledFiles();

            return;
        }

        File::deleteDirectory($old);
        $this->move($target, $old);

        try {
            $this->move($new, $target);
        } catch (ModuleException $e) {
            $this->move($old, $target);

            throw $e;
        }

        File::deleteDirectory($old);
        $this->forgetCompiledFiles();
    }

    /**
     * Hosts that never check for changed files would run the old ones.
     */
    private function forgetCompiledFiles(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    /**
     * Writes one entry and returns the bytes written.
     */
    private function extract(ZipArchive $zip, int $index, string $root, string $path, int $budget): int
    {
        $destination = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
        $this->makeFolder(dirname($destination));

        // Belt and braces: the segments were checked, but make sure the
        // folder really is inside the staging folder before writing.
        $directory = realpath(dirname($destination));

        if ($directory === false || ($directory !== $root && ! str_starts_with($directory, $root.DIRECTORY_SEPARATOR))) {
            throw new ModuleException("The zip contains a path that leads outside the module folder ({$path}).");
        }

        $in = @$zip->getStreamIndex($index);

        if ($in === false) {
            throw $this->damaged($path);
        }

        $out = @fopen($destination, 'xb');

        if ($out === false) {
            fclose($in);

            throw new ModuleException("Couldn't unpack {$path}. Check that modules/ is writable.");
        }

        try {
            $written = 0;
            $checksum = hash_init('crc32b');

            while (! feof($in)) {
                $chunk = @fread($in, 65536);

                if ($chunk === false) {
                    throw $this->damaged($path);
                }

                $written += strlen($chunk);
                hash_update($checksum, $chunk);

                if ($written > $budget) {
                    throw new ModuleException('The module is larger than '.config()->integer('modules.max_unpacked_mb').' MB unpacked.');
                }

                if (@fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new ModuleException("Couldn't write all of {$path}. The disk may be full.");
                }
            }
        } finally {
            fclose($in);
            fclose($out);
        }

        // PHP reads a zip without comparing its checksums.
        $stat = $zip->statIndex($index);

        if ($stat === false || $written !== $stat['size'] || hash_final($checksum) !== sprintf('%08x', $stat['crc'])) {
            throw $this->damaged($path);
        }

        return $written;
    }

    private function makeFolder(string $path): void
    {
        if (! is_dir($path) && ! @mkdir($path, 0755, true)) {
            throw new ModuleException("Couldn't make a folder in modules/. Check that it is writable.");
        }
    }

    private function move(string $from, string $to): void
    {
        if (! @rename($from, $to)) {
            throw new ModuleException("Couldn't move the module into place. Check that modules/ is writable.");
        }
    }

    private function damaged(string $path): ModuleException
    {
        return new ModuleException("The zip is damaged: {$path} can't be read. Download it again and upload that.");
    }

    private function maxBytes(): int
    {
        return config()->integer('modules.max_unpacked_mb') * 1024 * 1024;
    }
}
