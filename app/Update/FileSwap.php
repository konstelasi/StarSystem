<?php

namespace App\Update;

/**
 * Moves an unpacked release into place and back out again, by renaming.
 *
 * A rename is instant and all-or-nothing, so vendor/ is never half old and
 * half new, and a file such as public/index.php is replaced in one step, so
 * it is never missing. Every method works out what is left to do from what
 * is on disk, so a request that died halfway is finished by running it
 * again, and an undone swap can be applied again.
 *
 * Only what the release ships is touched: storage/ never, and public/,
 * modules/ and themes/ one entry at a time, so files the host or owner put
 * there, and modules and themes they installed, stay.
 */
class FileSwap
{
    /**
     * Top-level folders that hold things the owner adds. A release replaces
     * what it ships inside them, never the whole folder.
     */
    private const MERGED = ['public', 'modules', 'themes'];

    public function __construct(
        private readonly string $root,
        private readonly string $staging,
        private readonly string $backup,
    ) {}

    /**
     * The paths, relative to the install, that the release replaces.
     *
     * @return list<string>
     */
    public static function units(string $staging): array
    {
        $units = [];

        foreach (self::entries($staging) as $entry) {
            if ($entry === 'storage') {
                continue;
            }

            if (in_array($entry, self::MERGED, true)) {
                foreach (self::entries($staging.'/'.$entry) as $child) {
                    $units[] = $entry.'/'.$child;
                }

                continue;
            }

            $units[] = $entry;
        }

        sort($units);

        return $units;
    }

    /**
     * Of $units, the ones with no live counterpart yet, so restore() knows
     * to take them away again rather than expect a backup to put back.
     *
     * @param  list<string>  $units
     * @return list<string>
     */
    public function additions(array $units): array
    {
        return array_values(array_filter($units, fn (string $unit) => ! $this->exists($this->paths($unit)[0])));
    }

    /**
     * @param  list<string>  $units
     */
    public function apply(array $units): void
    {
        foreach ($units as $unit) {
            [$live, $staged, $backup] = $this->paths($unit);

            if (! $this->exists($staged)) {
                continue;
            }

            if ($this->isPlainFile($live) && $this->isPlainFile($staged)) {
                if (! $this->exists($backup)) {
                    $this->copy($live, $backup, $unit);
                } elseif (! $this->same($live, $backup)) {
                    throw new UpdateException("Can't replace [{$unit}]: a backup of it already exists.");
                }

                $this->rename($staged, $live, $unit);

                continue;
            }

            if ($this->exists($live)) {
                if ($this->exists($backup)) {
                    throw new UpdateException("Can't replace [{$unit}]: a backup of it already exists.");
                }

                $this->move($live, $backup, $unit);
            }

            $this->move($staged, $live, $unit);
        }
    }

    /**
     * Undoes apply(), putting the new unit back in staging. $added must be
     * the value additions() returned before apply() ran, so an added unit is
     * known to have no backup to restore even after this runs once and the
     * evidence for that is gone.
     *
     * Every unit's move is checked against what's still on disk before it
     * runs, so calling this again after it partly succeeded, or after it
     * fully succeeded, only finishes or repeats no work.
     *
     * @param  list<string>  $units
     * @param  list<string>  $added
     */
    public function restore(array $units, array $added = []): void
    {
        $added = array_flip($added);

        foreach (array_reverse($units) as $unit) {
            [$live, $staged, $backup] = $this->paths($unit);

            if (isset($added[$unit])) {
                // Never had a live counterpart, so putting it back means
                // only taking it away again.
                if (! $this->exists($staged) && $this->exists($live)) {
                    $this->move($live, $staged, $unit);
                }

                continue;
            }

            // No backup left means this unit was never swapped, or an
            // earlier call restored it. What's live must be left alone.
            if (! $this->exists($backup)) {
                continue;
            }

            if ($this->isPlainFile($backup) && $this->isPlainFile($live)) {
                if (! $this->exists($staged)) {
                    $this->copy($live, $staged, $unit);
                } elseif (! $this->same($live, $staged)) {
                    // The new file never arrived.
                    continue;
                }

                $this->rename($backup, $live, $unit);

                continue;
            }

            if ($this->exists($live)) {
                // Both still there, so the new folder never moved in.
                if ($this->exists($staged)) {
                    continue;
                }

                $this->move($live, $staged, $unit);
            }

            $this->move($backup, $live, $unit);
        }
    }

    /**
     * @return array{string, string, string}
     */
    private function paths(string $unit): array
    {
        return [$this->root.'/'.$unit, $this->staging.'/'.$unit, $this->backup.'/'.$unit];
    }

    private function move(string $from, string $to, string $unit): void
    {
        if ($this->exists($to)) {
            Files::remove($to);
        }

        $this->rename($from, $to, $unit);
    }

    /**
     * Replaces $to in one step when both are files.
     */
    private function rename(string $from, string $to, string $unit): void
    {
        $this->makeFolderFor($to);

        if (! @rename($from, $to)) {
            throw $this->failed($unit);
        }
    }

    /**
     * Written beside $to first, so $to is never half a file.
     */
    private function copy(string $from, string $to, string $unit): void
    {
        $this->makeFolderFor($to);

        if (! @copy($from, $to.'.part')) {
            throw $this->failed($unit);
        }

        $this->rename($to.'.part', $to, $unit);
    }

    private function makeFolderFor(string $path): void
    {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
    }

    private function failed(string $unit): UpdateException
    {
        return new UpdateException("Couldn't move [{$unit}]. Check that the site's folder can be written to.");
    }

    private function same(string $a, string $b): bool
    {
        return hash_file('sha256', $a) === hash_file('sha256', $b);
    }

    private function isPlainFile(string $path): bool
    {
        return is_file($path) && ! is_link($path);
    }

    private function exists(string $path): bool
    {
        return file_exists($path) || is_link($path);
    }

    /**
     * @return list<string>
     */
    private static function entries(string $dir): array
    {
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    }
}
