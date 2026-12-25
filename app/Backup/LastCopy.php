<?php

namespace App\Backup;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * How the last copy of the database ended. A download that breaks off can
 * look finished in a browser, so the Updates page says which it was.
 */
final class LastCopy
{
    private const KEY = 'database-copy:last';

    /**
     * How long a copy may be silent before it counts as stopped, which is also
     * how long it holds its lock.
     */
    public const SILENT_SECONDS = 600;

    public function started(): void
    {
        $this->write(['started_at' => now()->toIso8601String(), 'finished_at' => null, 'failed' => false]);
    }

    /**
     * A sign of life from a copy that takes long, written at most once in a
     * while.
     */
    public function stillGoing(): void
    {
        $last = Cache::get(self::KEY);

        if ($last !== null && Carbon::parse($last['seen_at'])->diffInSeconds(now()) >= 30) {
            $this->write($last);
        }
    }

    public function finished(): void
    {
        $this->write([...(array) Cache::get(self::KEY), 'finished_at' => now()->toIso8601String()]);
    }

    public function failed(): void
    {
        $this->write([...(array) Cache::get(self::KEY), 'failed' => true]);
    }

    /**
     * @return array{state: 'running'|'finished'|'failed', started: string, at: string}|null
     */
    public function state(): ?array
    {
        $last = Cache::get(self::KEY);

        if ($last === null) {
            return null;
        }

        $state = match (true) {
            $last['failed'] => 'failed',
            $last['finished_at'] !== null => 'finished',
            // The host ended the request before it could say anything.
            Carbon::parse($last['seen_at'])->addSeconds(self::SILENT_SECONDS)->isPast() => 'failed',
            default => 'running',
        };

        return ['state' => $state, 'started' => $last['started_at'], 'at' => $last['finished_at'] ?? $last['started_at']];
    }

    /**
     * @param  array<string, mixed>  $last
     */
    private function write(array $last): void
    {
        Cache::forever(self::KEY, [...$last, 'seen_at' => now()->toIso8601String()]);
    }
}
