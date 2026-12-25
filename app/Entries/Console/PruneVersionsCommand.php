<?php

namespace App\Entries\Console;

use App\Entries\VersionPruner;
use Illuminate\Console\Command;

class PruneVersionsCommand extends Command
{
    protected $signature = 'entries:prune-versions
        {--limit=5000 : Most versions to remove in this run}';

    protected $description = 'Remove old versions of entries that each site no longer keeps';

    public function handle(VersionPruner $pruner): int
    {
        $pruned = $pruner->prune(max(1, (int) $this->option('limit')));

        $this->components->info("Removed {$pruned} old version".($pruned === 1 ? '' : 's').' of entries.');

        return self::SUCCESS;
    }
}
