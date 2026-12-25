<?php

namespace Tests\Feature\Update;

use App\Update\MigrationRunner;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Throwable;

/**
 * Making a table ends the test's transaction, so tearDown removes what
 * each test made by hand.
 */
class MigrationRunnerTest extends TestCase
{
    use RefreshDatabase;

    private const FIRST = '2999_01_01_000001_probe_one';

    private const SECOND = '2999_01_01_000002_probe_two';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/starsystem-migrations-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        app('migrator')->path($this->dir);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('ss_probe_one');
        Schema::dropIfExists('ss_probe_two');
        DB::table('migrations')->where('migration', 'like', '2999_%')->delete();
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    public function test_a_migration_cut_after_its_table_was_made_runs_again(): void
    {
        $this->migration(self::FIRST, "Schema::create('ss_probe_one', fn (\$table) => \$table->id());");
        $this->note(['ss_probe_one' => null]);
        Schema::create('ss_probe_one', fn ($table) => $table->id());

        $this->assertTrue($this->runner()->run(10.0));
        $this->assertContains(self::FIRST, app('migrator')->getRepository()->getRan());
        $this->assertFileDoesNotExist($this->dir.'/note.json');
    }

    public function test_a_table_that_was_there_before_is_never_dropped(): void
    {
        $this->migration(self::FIRST, "Schema::create('ss_probe_one', fn (\$table) => \$table->id());");
        Schema::create('ss_probe_one', fn ($table) => $table->id());
        DB::table('ss_probe_one')->insert(['id' => 7]);

        try {
            $this->runner()->run(10.0);
            $this->fail('The migration should not have run.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('already exists', $e->getMessage());
        }

        $this->assertSame(1, DB::table('ss_probe_one')->count());
    }

    public function test_it_stops_when_the_time_is_up_after_at_least_one(): void
    {
        $this->migration(self::FIRST, "Schema::create('ss_probe_one', fn (\$table) => \$table->id());");
        $this->migration(self::SECOND, "Schema::create('ss_probe_two', fn (\$table) => \$table->id());");

        $this->assertFalse($this->runner()->run(0.0));
        $this->assertTrue(Schema::hasTable('ss_probe_one'));
        $this->assertFalse(Schema::hasTable('ss_probe_two'));
        $this->assertTrue($this->runner()->run(0.0));
        $this->assertTrue(Schema::hasTable('ss_probe_two'));
    }

    public function test_a_cut_column_addition_is_removed_and_added_again(): void
    {
        Schema::create('ss_probe_one', fn ($table) => $table->id());
        $this->migration(self::FIRST, "Schema::table('ss_probe_one', function (\$table) {\n\$table->string('title')->nullable();\n\$table->index('title');\n});");
        $this->note(['ss_probe_one' => ['columns' => ['id'], 'indexes' => ['primary'], 'foreign' => []]]);
        Schema::table('ss_probe_one', function ($table) {
            $table->string('title')->nullable();
            $table->index('title');
        });

        $this->assertTrue($this->runner()->run(10.0));
        $this->assertTrue(Schema::hasColumn('ss_probe_one', 'title'));
    }

    private function runner(): MigrationRunner
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');

        return new MigrationRunner($migrator, $this->dir.'/note.json');
    }

    private function migration(string $name, string $up): void
    {
        file_put_contents("{$this->dir}/{$name}.php", <<<PHP
            <?php

            use Illuminate\\Database\\Migrations\\Migration;
            use Illuminate\\Support\\Facades\\Schema;

            return new class extends Migration
            {
                public function up(): void
                {
                    {$up}
                }
            };
            PHP);
    }

    /**
     * @param  array<string, mixed>  $tables
     */
    private function note(array $tables): void
    {
        file_put_contents($this->dir.'/note.json', json_encode(['migration' => self::FIRST, 'tables' => $tables]));
    }
}
