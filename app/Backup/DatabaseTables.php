<?php

namespace App\Backup;

use Illuminate\Support\Str;
use PDO;
use RuntimeException;

/**
 * Which tables of the database are StarSystem's. A shared host often puts
 * several programs in one database, so a table is taken only when its name
 * says it is ours.
 */
final class DatabaseTables
{
    /**
     * StarSystem's, its modules' and StarDust's tables by the start of a name.
     */
    private const STARTS = ['ss_', 'mod_', 'stardust_', 'entry_slots_page_'];

    private const NAMES = [
        'entry_data', 'backfill_checkpoints', 'users', 'migrations', 'password_reset_tokens',
        'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
    ];

    /**
     * Rows that only mean something to the running site: who is signed in,
     * kept answers and work that waits.
     */
    private const WITHOUT_ROWS = [
        'sessions', 'cache', 'cache_locks', 'password_reset_tokens', 'jobs', 'job_batches', 'failed_jobs',
        'ss_webhook_calls',
    ];

    /**
     * @return array<string, bool> Table name to whether its rows are copied.
     */
    public function of(PDO $pdo): array
    {
        $statement = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")
            ?: throw new RuntimeException('The database did not list its tables.');
        $tables = [];

        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$name]) {
            if (in_array($name, self::NAMES, true) || Str::startsWith($name, self::STARTS)) {
                $tables[$name] = ! in_array($name, self::WITHOUT_ROWS, true);
            }
        }

        return $tables;
    }
}
