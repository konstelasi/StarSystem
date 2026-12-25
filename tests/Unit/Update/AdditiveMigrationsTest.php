<?php

namespace Tests\Unit\Update;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * An update that fails puts the previous version's files back and leaves the
 * database alone, so that version has to keep working on the newer tables.
 */
class AdditiveMigrationsTest extends TestCase
{
    /**
     * No version has been released yet, so nothing has to run on the tables
     * of the migrations named up to here, and they may change what they like.
     */
    private const FIRST_RELEASE = '2026_12_25_999999';

    public function test_every_migration_since_the_first_release_only_adds(): void
    {
        $refused = [];

        foreach (glob(dirname(__DIR__, 3).'/database/migrations/*.php') ?: [] as $file) {
            $name = basename($file, '.php');

            if ($name > self::FIRST_RELEASE) {
                foreach ($this->problems((string) file_get_contents($file)) as $problem) {
                    $refused[] = "{$name}: {$problem}";
                }
            }
        }

        $this->assertSame([], $refused, 'An update that fails puts the previous version back on this database, so a migration may only add.');
    }

    #[TestWith(["Schema::dropIfExists('ss_a');"])]
    #[TestWith(["Schema::rename('ss_a', 'ss_b');"])]
    #[TestWith(["Schema::table('ss_a', fn (\$table) => \$table->dropColumn('b'));"])]
    #[TestWith(["Schema::table('ss_a', function (\$table) {\n    \$table->string('b')->nullable()->change();\n});"])]
    #[TestWith(["DB::table('ss_a')->where('b', 1)->delete();"])]
    #[TestWith(["DB::statement('ALTER TABLE ss_a MODIFY b int');"])]
    #[TestWith(["Schema::table('ss_a', function (\$table) {\n    \$table->string('b');\n});"])]
    #[TestWith(["Schema::table('ss_a', function (\$table) {\n    \$table->unique(['b']);\n});"])]
    public function test_a_change_the_previous_version_could_not_live_with_is_refused(string $body): void
    {
        $this->assertNotSame([], $this->problems($this->migration($body)));
    }

    #[TestWith(["Schema::create('ss_a', function (\$table) {\n    \$table->id();\n    \$table->string('b')->unique();\n});"])]
    #[TestWith(["Schema::table('ss_a', function (\$table) {\n    \$table->string('b')->nullable()->after('id');\n    \$table->boolean('c')->default(false);\n    \$table->index(['b', 'c']);\n});"])]
    #[TestWith(["DB::table('ss_a')->insertOrIgnore(['b' => 1]);"])]
    public function test_an_addition_passes(string $body): void
    {
        $this->assertSame([], $this->problems($this->migration($body)));
    }

    public function test_only_up_is_read(): void
    {
        $this->assertSame([], $this->problems($this->migration('')));
    }

    private function migration(string $up): string
    {
        return "function up(): void\n{\n{$up}\n}\n\nfunction down(): void\n{\n    Schema::dropIfExists('ss_a');\n}\n";
    }

    /**
     * @return list<string>
     */
    private function problems(string $source): array
    {
        preg_match('/function up\(.*?(?=function down\(|\z)/s', $source, $match);
        $up = $match[0] ?? '';
        $problems = [];

        foreach (['/\bdrop\w*\(/i', '/\brename\w*\(/i', '/->(change|delete|truncate)\(/', '/\b(DROP|RENAME|MODIFY|TRUNCATE)\b/'] as $pattern) {
            if (preg_match($pattern, $up, $found) === 1) {
                $problems[] = "uses {$found[0]}";
            }
        }

        // The previous version inserts rows without a new column, and its
        // rows may break a new constraint.
        foreach (explode('Schema::table(', $up) as $i => $block) {
            if ($i === 0) {
                continue;
            }

            foreach (explode(';', $this->closure($block)) as $statement) {
                if (! str_contains($statement, '$table->')) {
                    continue;
                }

                $statement = trim(substr($statement, (int) strpos($statement, '$table->')));

                if (preg_match('/->(unique|primary|foreign|constrained)\(/', $statement) === 1) {
                    $problems[] = "adds a constraint to an existing table with {$statement}";
                } elseif (preg_match('/^\$table->(index|fullText|spatialIndex)\(/', $statement) !== 1
                    && preg_match('/->(nullable|default|useCurrent)\(|\$table->(timestamps|softDeletes)\w*\(/', $statement) !== 1) {
                    $problems[] = "adds a column an old insert would leave out with {$statement}";
                }
            }
        }

        return $problems;
    }

    /**
     * The text up to where the call that opens $block closes.
     */
    private function closure(string $block): string
    {
        $depth = 1;

        for ($i = 0, $length = strlen($block); $i < $length; $i++) {
            $depth += match ($block[$i]) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            if ($depth === 0) {
                return substr($block, 0, $i);
            }
        }

        return $block;
    }
}
