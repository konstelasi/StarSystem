<?php

namespace App\Files;

use Throwable;

/**
 * Removes the bytes of files deleted more than files.trash_days ago, for
 * every site at once. Deleting only hides a file, so without this a shared
 * host's disk quota would fill with files nobody can see.
 *
 * Works in small batches so a daily run inside schedule:run stays short
 * even after a big clean-up.
 */
class TrashPurger
{
    public function __construct(private readonly FileStore $store) {}

    /**
     * A file that can't be removed is reported and left for the next run.
     * The run goes on past it, and ends after $limit purged or $limit
     * failed.
     *
     * @return int how many files were purged
     */
    public function purge(int $limit = 200): int
    {
        $purged = 0;
        $failed = 0;
        $last = 0;

        while ($purged < $limit && $failed < $limit) {
            $files = File::withoutGlobalScope('site')
                ->onlyTrashed()
                ->where('deleted_at', '<', now()->subDays(config()->integer('files.trash_days')))
                ->where('id', '>', $last)
                ->orderBy('id')
                ->limit(min(50, $limit - $purged))
                ->get();

            if ($files->isEmpty()) {
                break;
            }

            foreach ($files as $file) {
                $last = $file->id;

                try {
                    $this->store->purge($file);
                    $purged++;
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                }
            }
        }

        return $purged;
    }
}
