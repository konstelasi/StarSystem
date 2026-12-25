<?php

namespace App\Backup;

use App\StarDust\StarDustFactory;
use App\Update\Updater;
use Closure;
use PDO;
use Pdo\Mysql;
use PDOStatement;
use RuntimeException;

/**
 * Writes StarSystem's tables as plain SQL that a host's import tool accepts.
 *
 * The rows are all from the moment the copy began, which one read
 * transaction on one connection gives. That is why the copy is made in a
 * single request and never split over several.
 */
class DatabaseCopy
{
    /**
     * A new INSERT starts after this many bytes, well under the packet limit
     * of a small host's server.
     */
    private const STATEMENT_BYTES = 500_000;

    /**
     * Set both while reading and in the file, so that text is escaped and
     * times are written the way they will be read back.
     */
    private const SESSION = [
        'SET NAMES utf8mb4',
        "SET time_zone = '+00:00'",
        "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'",
    ];

    public function __construct(
        private readonly StarDustFactory $stardust,
        private readonly DatabaseTables $tables,
        private readonly Updater $updater,
    ) {}

    /**
     * @param  Closure(string): void  $out  Takes the next piece of the file.
     */
    public function write(Closure $out): void
    {
        $pdo = $this->connect();
        $tables = $this->tables->of($pdo);
        $creates = $columns = [];

        foreach (array_keys($tables) as $table) {
            $creates[$table] = $this->query($pdo, "SHOW CREATE TABLE `{$table}`")->fetchAll(PDO::FETCH_NUM)[0][1];
            $columns[$table] = $this->columns($pdo, $table);
        }

        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        // A table made in between would be missing from the file while the
        // rows just frozen may already point at it.
        if ($this->tables->of($pdo) !== $tables) {
            throw new RuntimeException('The tables changed as the copy began.');
        }

        $out('-- A copy of the database of StarSystem '.$this->updater->currentVersion().', made '.gmdate('Y-m-d H:i')." UTC.\n"
            ."-- Importing this file replaces the tables named in it.\n\n"
            .implode(";\n", [...self::SESSION, 'SET FOREIGN_KEY_CHECKS = 0']).";\n");

        // Reading a table locks its shape until the transaction ends, and a
        // change that waits for that holds up every page behind it. Rolling
        // back to here after each table gives the lock up and keeps the view
        // of the rows. MariaDB with its binary log on keeps the lock anyway.
        $pdo->exec('SAVEPOINT before_table');

        foreach ($tables as $table => $withRows) {
            $out("\nDROP TABLE IF EXISTS `{$table}`;\n{$creates[$table]};\n");

            if ($withRows) {
                $this->rows($pdo, $table, $columns[$table], $out);
                $pdo->exec('ROLLBACK TO SAVEPOINT before_table');
            }
        }

        $pdo->exec('COMMIT');

        $out("\n-- End of the copy\n");
    }

    /**
     * Its own connection, which keeps the long read away from the request's.
     * Rows come one at a time, as the text the server sends.
     */
    private function connect(): PDO
    {
        [$dsn, $user, $password] = $this->stardust->credentials();

        $pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => true,
            PDO::ATTR_STRINGIFY_FETCHES => true,
            Mysql::ATTR_USE_BUFFERED_QUERY => false,
        ]);

        foreach (self::SESSION as $statement) {
            $pdo->exec($statement);
        }

        return $pdo;
    }

    private function query(PDO $pdo, string $sql): PDOStatement
    {
        return $pdo->query($sql) ?: throw new RuntimeException('The database refused a query.');
    }

    /**
     * The columns to copy, name to how its value is read and written. A
     * generated column is left out, because the database refuses a value
     * for it.
     *
     * @return array<string, array{select: string, binary: bool}>
     */
    private function columns(PDO $pdo, string $table): array
    {
        $columns = [];

        foreach ($this->query($pdo, "SHOW FULL COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $column) {
            // Not DEFAULT_GENERATED, which only says the default is computed.
            if (preg_match('/(VIRTUAL|STORED) GENERATED/i', $column['Extra'])) {
                continue;
            }

            $name = '`'.str_replace('`', '``', $column['Field']).'`';

            $columns[$name] = [
                // A FLOAT is sent with too few digits unless read as a DOUBLE.
                'select' => str_starts_with($column['Type'], 'float') ? "{$name} + 0e0" : $name,
                'binary' => (bool) preg_match('/binary|blob|geometry|point|linestring|polygon/i', $column['Type']),
            ];
        }

        return $columns;
    }

    /**
     * @param  array<string, array{select: string, binary: bool}>  $columns
     * @param  Closure(string): void  $out
     */
    private function rows(PDO $pdo, string $table, array $columns, Closure $out): void
    {
        $head = "INSERT INTO `{$table}` (".implode(', ', array_keys($columns)).") VALUES\n";
        $binary = array_column($columns, 'binary');
        $statement = $this->query($pdo, 'SELECT '.implode(', ', array_column($columns, 'select'))." FROM `{$table}`");
        $piece = '';

        while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
            $values = [];

            foreach ($row as $i => $value) {
                $values[] = match (true) {
                    $value === null => 'NULL',
                    ! $binary[$i] => $pdo->quote($value),
                    $value === '' => "''",
                    default => '0x'.bin2hex($value),
                };
            }

            $piece .= ($piece === '' ? $head : ",\n").'('.implode(', ', $values).')';

            if (strlen($piece) >= self::STATEMENT_BYTES) {
                $out($piece.";\n");
                $piece = '';
            }
        }

        $statement->closeCursor();

        if ($piece !== '') {
            $out($piece.";\n");
        }
    }
}
