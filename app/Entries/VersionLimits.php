<?php

namespace App\Entries;

use App\Sites\CurrentSite;

/**
 * How long the current site keeps old versions of its entries, in its
 * settings under `entry_history`. A number it never chose, or one that makes
 * no sense, is the default from config/starsystem.php.
 */
final class VersionLimits
{
    public const MOST_DAYS = 3650;

    public const MOST_COUNT = 1000;

    public function __construct(private readonly CurrentSite $site) {}

    /**
     * Days a version is kept after it was replaced, or 0 for good.
     */
    public function days(): int
    {
        return $this->stored('days', 0, self::MOST_DAYS) ?? config()->integer('starsystem.entries.version_days');
    }

    /**
     * Most old versions kept of one entry.
     */
    public function count(): int
    {
        return $this->stored('count', 1, self::MOST_COUNT) ?? config()->integer('starsystem.entries.version_count');
    }

    public function save(int $days, int $count): void
    {
        $site = $this->site->get();

        $site->update(['settings' => [...($site->settings ?? []), 'entry_history' => ['days' => $days, 'count' => $count]]]);
    }

    private function stored(string $key, int $least, int $most): ?int
    {
        $value = $this->site->get()->settings['entry_history'][$key] ?? null;

        return is_int($value) && $value >= $least && $value <= $most ? $value : null;
    }
}
