<?php

namespace App\Update;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Tells apart what a release shipped and the owner left alone from what the
 * owner changed, among the files an owner is likely to edit: .htaccess,
 * what sits in public/, and themes. Everything else is program code and is
 * always replaced, modules included.
 *
 * A release records the fingerprint of each such file in bootstrap/, and
 * the next update compares the live one with it. Plain PHP, so the release
 * build and the updater share it.
 *
 * A host's panel adds its own marked block to .htaccess, such as the one
 * that picks the PHP version. Those lines aren't the owner's changes, and
 * they go along into the new file.
 */
final class OwnerFiles
{
    public const MANIFEST = 'bootstrap/shipped.json';

    public static function covers(string $unit): bool
    {
        return $unit === '.htaccess'
            || str_starts_with($unit, 'themes/')
            || (str_starts_with($unit, 'public/') && $unit !== 'public/index.php' && $unit !== 'public/build');
    }

    /**
     * A folder gives one value for all it holds, so a theme is kept or
     * replaced as a whole. Half of the owner's mixed with half of a new one
     * could fail to render.
     */
    public static function fingerprint(string $path): string
    {
        if (! is_dir($path)) {
            if (basename($path) !== '.htaccess') {
                return (string) hash_file('sha256', $path);
            }

            $own = self::hostBlocks((string) file_get_contents($path))['rest'];

            return hash('sha256', trim(str_replace("\r\n", "\n", $own)));
        }

        $lines = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            /** @var SplFileInfo $file */
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($path) + 1));
            $lines[] = $relative."\0".hash_file('sha256', $file->getPathname())."\n";
        }

        sort($lines, SORT_STRING);

        return hash('sha256', implode('', $lines));
    }

    /**
     * @return array<string, string> Unit to fingerprint.
     */
    public static function manifest(string $root): array
    {
        $manifest = [];

        foreach (FileSwap::units($root) as $unit) {
            if (self::covers($unit)) {
                $manifest[$unit] = self::fingerprint($root.'/'.$unit);
            }
        }

        return $manifest;
    }

    /**
     * Splits an .htaccess into the blocks between a BEGIN and an END comment
     * and everything else. `top` holds the blocks that come before any other
     * line, `bottom` the ones after. A BEGIN without an END isn't a block.
     *
     * @return array{top: string, bottom: string, rest: string}
     */
    public static function hostBlocks(string $text): array
    {
        preg_match_all('/^[ \t]*#[^\n]*\bBEGIN\b[^\n]*\n.*?^[ \t]*#[^\n]*\bEND\b[^\n]*(?:\n|\z)/ms', $text, $matches, PREG_OFFSET_CAPTURE);

        $top = $bottom = [];
        $rest = '';
        $at = 0;

        foreach ($matches[0] as [$block, $offset]) {
            $rest .= substr($text, $at, $offset - $at);

            if (trim($rest) === '') {
                $top[] = rtrim($block);
            } else {
                $bottom[] = rtrim($block);
            }

            $at = $offset + strlen($block);
        }

        return ['top' => implode("\n\n", $top), 'bottom' => implode("\n\n", $bottom), 'rest' => $rest.substr($text, $at)];
    }

    /**
     * Puts the host's blocks of $live around the new file in $staged. Doing
     * it twice gives the same file.
     */
    public static function carryHostBlocks(string $live, string $staged): void
    {
        $host = self::hostBlocks(is_file($live) ? (string) file_get_contents($live) : '');

        if ($host['top'] === '' && $host['bottom'] === '') {
            return;
        }

        $shipped = trim(self::hostBlocks((string) file_get_contents($staged))['rest']);
        $merged = implode("\n\n", array_filter([$host['top'], $shipped, $host['bottom']]))."\n";

        file_put_contents($staged.'.tmp', $merged);
        rename($staged.'.tmp', $staged);
    }

    /**
     * What an update does with a unit it ships.
     *
     * @param  array<string, mixed>|null  $shipped  The installed release's manifest, if it has one.
     * @return 'replace'|'keep'|'skip' `skip` leaves the live side alone with nothing to tell the owner.
     */
    public static function decide(string $unit, string $root, string $staging, ?array $shipped): string
    {
        if (! self::covers($unit)) {
            return 'replace';
        }

        $live = $root.'/'.$unit;
        $before = $shipped[$unit] ?? null;

        // The owner removed it, unless the release never had it.
        if (! file_exists($live)) {
            return $before !== null ? 'skip' : 'replace';
        }

        $new = self::fingerprint($staging.'/'.$unit);
        $current = self::fingerprint($live);

        return match (true) {
            $current === $new, $current === $before => 'replace',
            $before === $new => 'skip',
            default => 'keep',
        };
    }
}
