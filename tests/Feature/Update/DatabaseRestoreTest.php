<?php

namespace Tests\Feature\Update;

use App\Backup\DatabaseCopy;
use App\Backup\DatabaseTables;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaManager;
use App\StarDust\StarDustFactory;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * A copy of the database, imported into a second one and compared row by row.
 *
 * The copy reads on a connection of its own, so the rows have to be committed
 * and these tests can't run inside a transaction.
 */
class DatabaseRestoreTest extends TestCase
{
    use DatabaseMigrations;
    use UsesStarDust;

    private const AWKWARD = "O'Brien said \"hi\"; then\r\nleft \\ for the 🌍 café -- /* not a comment */";

    private ?string $second = null;

    protected function tearDown(): void
    {
        $pdo = $this->connect();
        $pdo->exec('DROP TABLE IF EXISTS mod_copy_values, wp_posts');

        if ($this->second !== null) {
            $pdo->exec("DROP DATABASE IF EXISTS `{$this->second}`");
        }

        parent::tearDown();
    }

    public function test_the_copy_can_be_imported_and_holds_the_same_rows(): void
    {
        $this->secondDatabase();
        $source = $this->connect();
        $this->fillContent();
        $this->fillAwkwardValues($source);

        $source->exec('CREATE TABLE wp_posts (id INT PRIMARY KEY, title VARCHAR(50))');
        $source->exec("INSERT INTO wp_posts VALUES (1, 'A stranger')");

        $sql = '';
        app(DatabaseCopy::class)->write(function (string $piece) use (&$sql, $source): void {
            // Changed after the copy began, so the copy must not have it.
            if ($sql === '') {
                $source->exec("UPDATE mod_copy_values SET words = 'too late' WHERE id = 2");
            }

            $sql .= $piece;
        });
        $source->exec('UPDATE mod_copy_values SET words = NULL WHERE id = 2');

        $this->assertStringEndsWith("\n-- End of the copy\n", $sql);
        $this->assertStringNotContainsString('wp_posts', $sql);
        $this->assertStringNotContainsString('too late', $sql);

        // Twice, the second time over tables that already exist.
        $this->import($sql);
        $this->import($sql);

        // A new one, since the file leaves its own time zone and SQL mode
        // behind on the connection that runs it.
        $restore = $this->connect($this->second);

        $tables = app(DatabaseTables::class)->of($source);
        $this->assertArrayHasKey('entry_slots_page_1', $tables);
        $this->assertSame(array_keys($tables), array_keys(app(DatabaseTables::class)->of($restore)));

        foreach ($tables as $table => $withRows) {
            $this->assertSame($this->create($source, $table), $this->create($restore, $table), $table);
            $this->assertSame($withRows ? $this->rows($source, $table) : [], $this->rows($restore, $table), $table);
        }

        foreach (['users', 'entry_data', 'entry_slots_page_1', 'mod_copy_values', 'ss_models', 'stardust_fields'] as $table) {
            $this->assertNotEmpty($this->rows($restore, $table), $table);
        }

        $this->assertNotEmpty($this->rows($source, 'sessions'));
    }

    public function test_a_table_can_be_changed_once_the_copy_has_read_it(): void
    {
        $source = $this->connect();
        [$version, $binaryLog] = $source->query('SELECT VERSION(), @@log_bin')->fetch(PDO::FETCH_NUM);

        if (str_contains($version, 'MariaDB') && $binaryLog === '1') {
            $this->markTestSkipped('MariaDB keeps these locks while its binary log is on.');
        }

        $webhook = DB::table('ss_webhooks')->insertGetId(['tenant_id' => $this->site->id, 'name' => 'Build', 'url' => 'kept', 'host' => 'example.com', 'secret' => 'kept']);
        DB::table('ss_webhook_calls')->insert(['webhook_id' => $webhook, 'changed' => '[]', 'next_at' => now()]);

        $names = array_keys(app(DatabaseTables::class)->of($source));
        $next = $names[array_search('ss_activity', $names, true) + 1];

        $other = $this->connect();
        $other->exec('SET SESSION lock_wait_timeout = 1');

        $sql = '';
        $changed = false;
        app(DatabaseCopy::class)->write(function (string $piece) use (&$sql, &$changed, $next, $other): void {
            if (str_contains($piece, "DROP TABLE IF EXISTS `{$next}`")) {
                $other->exec("ALTER TABLE ss_activity COMMENT = 'x'");
                $changed = true;
            }

            $sql .= $piece;
        });
        $other->exec("ALTER TABLE ss_activity COMMENT = ''");

        $this->assertTrue($changed);
        $this->assertStringEndsWith("\n-- End of the copy\n", $sql);
        // A call that waits would be sent again from an old copy.
        $this->assertStringContainsString('CREATE TABLE `ss_webhook_calls`', $sql);
        $this->assertStringNotContainsString('INSERT INTO `ss_webhook_calls`', $sql);
        $this->assertStringContainsString('INSERT INTO `ss_webhooks`', $sql);
    }

    public function test_every_table_of_a_fresh_install_is_listed(): void
    {
        $this->fillContent();
        $source = $this->connect();

        $all = $source->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);

        $this->assertSame([], array_values(array_diff($all, array_keys(app(DatabaseTables::class)->of($source)))));
    }

    private function connect(?string $database = null): PDO
    {
        [$dsn, $user, $password] = app(StarDustFactory::class)->credentials();

        if ($database !== null) {
            $dsn = preg_replace('/dbname=[^;]+/', "dbname={$database}", $dsn);
        }

        return new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => true,
            PDO::ATTR_STRINGIFY_FETCHES => true,
        ]);
    }

    private function secondDatabase(): void
    {
        $name = DB::connection()->getDatabaseName().'_restore';

        try {
            $this->connect()->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (PDOException $e) {
            $this->markTestSkipped("The test account can't make the database {$name} to import into: {$e->getMessage()}");
        }

        $this->second = $name;
    }

    private function fillContent(): void
    {
        User::factory()->installOwner()->create(['name' => self::AWKWARD]);

        $result = app(SchemaManager::class)->createModel(new ModelSchema('notes', 'Notes', fields: [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text', filterable: true),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'textarea'),
            new FieldSpec((string) Str::uuid(), 'price', 'Price', 'number', filterable: true),
            new FieldSpec((string) Str::uuid(), 'starts_at', 'Starts at', 'datetime', filterable: true),
        ]));
        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());
        $this->drain();

        $model = $result->model->stardust_model_id;
        $this->writeEntry($model, ['title' => self::AWKWARD, 'body' => self::AWKWARD, 'price' => 0.1 + 0.2, 'starts_at' => '2026-12-25 10:00:00']);
        $this->writeEntry($model, ['title' => 'Plain', 'body' => null, 'price' => -1234567.891011]);
        $this->drain();
    }

    /**
     * No table of StarSystem holds every kind of value a module's table may.
     */
    private function fillAwkwardValues(PDO $pdo): void
    {
        $pdo->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
        $pdo->exec(<<<'SQL'
            CREATE TABLE mod_copy_values (
                id INT AUTO_INCREMENT PRIMARY KEY,
                words TEXT NULL,
                bytes VARBINARY(32) NULL,
                raw LONGBLOB NULL,
                ratio DOUBLE NULL,
                small FLOAT NULL,
                price DECIMAL(20, 6) NULL,
                big BIGINT UNSIGNED NULL,
                day DATE NULL,
                moment DATETIME(6) NULL,
                stamp TIMESTAMP NULL,
                data JSON NULL,
                size INT AS (CHAR_LENGTH(words)) VIRTUAL,
                head VARBINARY(8) AS (LEFT(words, 8)) STORED
            ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $insert = $pdo->prepare('INSERT INTO mod_copy_values (id, words, bytes, raw, ratio, small, price, big, day, moment, stamp, data) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $bytes = implode('', array_map(chr(...), range(0, 31)));
        $json = json_encode(['text' => self::AWKWARD, 'none' => null, 'list' => [1, 2.5, true]]);

        $insert->execute([0, self::AWKWARD."\0\x1a", $bytes, str_repeat("\xff\x00'", 1000), '0.30000000000000004', '1.2345678', '-12345678901234.000001', '18446744073709551615', '0000-00-00', '0000-00-00 00:00:00', '2026-12-25 23:59:59', $json]);
        $insert->execute([1, '', '', '', '1.7976931348623157e308', '-3.4e38', '0', '0', '2026-12-25', '2026-12-25 10:00:00.123456', null, '[]']);
        $insert->execute([2, null, null, null, null, null, null, null, null, null, null, null]);

        // Enough to need more than one statement.
        foreach (range(3, 8) as $id) {
            $insert->execute([$id, str_repeat('ü', 30_000), null, str_repeat(random_bytes(100), 1000), null, null, null, null, null, null, null, null]);
        }

        // Rows the copy must leave behind, in tables it keeps empty.
        $pdo->exec("INSERT INTO sessions (id, payload, last_activity) VALUES ('s', 'signed in', 1)");
        $pdo->exec("INSERT INTO cache (`key`, value, expiration) VALUES ('k', 'kept', 1)");
        $pdo->exec("INSERT INTO password_reset_tokens (email, token) VALUES ('a@example.com', 'hash')");
    }

    private function import(string $sql): void
    {
        $pdo = $this->connect($this->second);

        // The server splits the statements, as it does for any import tool.
        // A comment after the last one is an empty statement to it.
        $statement = $pdo->query(substr($sql, 0, -strlen("\n-- End of the copy\n")));

        while ($statement->nextRowset()) {
            // Each one raises its own error.
        }
    }

    private function create(PDO $pdo, string $table): string
    {
        // MySQL names a column's character set on an imported table even where
        // it is the table's own.
        return str_replace(' CHARACTER SET utf8mb4', '', $pdo->query("SHOW CREATE TABLE `{$table}`")->fetchAll(PDO::FETCH_NUM)[0][1]);
    }

    /**
     * Each row as one short line, so a difference is readable.
     *
     * @return list<string>
     */
    private function rows(PDO $pdo, string $table): array
    {
        $rows = array_map(
            fn (array $row): string => implode(' | ', array_map(
                fn (string $column, ?string $value): string => $column.'='.($value === null ? 'NULL' : (strlen($value) > 40 ? md5($value) : bin2hex($value))),
                array_keys($row),
                $row,
            )),
            $pdo->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC),
        );
        sort($rows);

        return $rows;
    }
}
