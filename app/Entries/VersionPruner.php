<?php

namespace App\Entries;

use App\Models\EntryVersion;
use App\Models\Site;
use App\Sites\CurrentSite;
use Carbon\CarbonImmutable;

/**
 * Removes the versions a site no longer keeps: those replaced longer ago than
 * its days, and the oldest of an entry that has more than its count.
 *
 * Age counts from when a version was replaced and not from when it was saved.
 * Otherwise a text that stood for a year would be gone the night after
 * somebody changed it.
 *
 * The limit keeps one run inside schedule:run's minute on shared hosting.
 * Whatever is left goes on the next run.
 */
class VersionPruner
{
    /**
     * Rows deleted, or entries looked at, per query.
     */
    private const BATCH = 500;

    public function __construct(
        private readonly CurrentSite $current,
        private readonly VersionLimits $limits,
    ) {}

    /**
     * @return int how many versions were removed
     */
    public function prune(int $limit = 5000): int
    {
        $previous = $this->current->has() ? $this->current->get() : null;
        $pruned = 0;

        try {
            foreach (Site::query()->orderBy('id')->get() as $site) {
                $this->current->set($site);

                $pruned += $this->tooOld($limit - $pruned);
                $pruned += $this->tooMany($limit - $pruned);

                if ($pruned >= $limit) {
                    break;
                }
            }

            return $pruned;
        } finally {
            $previous === null ? $this->current->forget() : $this->current->set($previous);
        }
    }

    private function tooOld(int $limit): int
    {
        $days = $this->limits->days();

        if ($days === 0) {
            return 0;
        }

        $cutoff = CarbonImmutable::now()->subDays($days);
        $pruned = 0;

        while ($pruned < $limit) {
            $ids = EntryVersion::query()
                ->where('replaced_at', '<', $cutoff)
                ->orderBy('replaced_at')
                ->limit(min(self::BATCH, $limit - $pruned))
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $pruned += EntryVersion::query()->whereIn('id', $ids)->delete();
        }

        return $pruned;
    }

    private function tooMany(int $limit): int
    {
        $count = $this->limits->count();
        $pruned = 0;

        if ($limit <= 0) {
            return 0;
        }

        $crowded = EntryVersion::query()
            ->select('entry_id')
            ->groupBy('entry_id')
            ->havingRaw('count(*) > ?', [$count])
            ->limit(self::BATCH)
            ->pluck('entry_id');

        foreach ($crowded as $entryId) {
            if ($pruned >= $limit) {
                break;
            }

            $ids = EntryVersion::query()
                ->where('entry_id', $entryId)
                ->orderByDesc('version')
                ->skip($count)
                ->limit($limit - $pruned)
                ->pluck('id');

            foreach ($ids->chunk(self::BATCH) as $chunk) {
                $pruned += EntryVersion::query()->whereIn('id', $chunk)->delete();
            }
        }

        return $pruned;
    }
}
