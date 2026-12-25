<?php

namespace App\Update;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Runs the pending migrations one at a time, so a host's time limit can't
 * leave one half done for good. MySQL and MariaDB commit each table change
 * at once, so a cut migration leaves a table that isn't recorded, and every
 * later try stops at "table already exists".
 *
 * Before each migration a note records what its tables held. After a cut or
 * failed run, only what appeared since is removed. down() isn't used, since
 * it would also drop a table that was there before, such as another
 * program's `users` on a shared database.
 *
 * Rows a migration writes into a table that already existed stay, so such a
 * migration has to be safe to run twice (insertOrIgnore, updateOrInsert).
 */
class MigrationRunner
{
    public function __construct(
        private readonly Migrator $migrator,
        private readonly string $notePath,
    ) {}

    /**
     * @return array<string, string> Name to path, in the order they run.
     */
    public function pending(): array
    {
        $files = $this->migrator->getMigrationFiles([...$this->migrator->paths(), database_path('migrations')]);

        if (! $this->migrator->repositoryExists()) {
            return $files;
        }

        return array_diff_key($files, array_flip($this->migrator->getRepository()->getRan()));
    }

    /**
     * Run migrations until none is pending or $seconds have passed, and at
     * least one. Returns whether none is left.
     */
    public function run(float $seconds): bool
    {
        if (! $this->migrator->repositoryExists()) {
            $this->migrator->getRepository()->createRepository();
        }

        $this->recover();

        $deadline = microtime(true) + $seconds;
        $ran = false;

        foreach ($this->pending() as $name => $path) {
            if ($ran && microtime(true) >= $deadline) {
                return false;
            }

            $note = $this->write($name, $path);

            try {
                $this->migrator->requireFiles([$path]);
                $this->migrator->runPending([$path]);
            } catch (Throwable $e) {
                try {
                    $this->undo($note);
                    $this->forget();
                } catch (Throwable $undo) {
                    // The note stays, so the next run tries again.
                    Log::error("Couldn't remove what migration [{$name}] left behind.", ['exception' => $undo]);
                }

                throw $e;
            }

            $this->forget();
            $ran = true;
        }

        return true;
    }

    /**
     * Deal with the note of a run that never got to delete it.
     */
    private function recover(): void
    {
        /** @var array{migration: string, tables: array<string, array{columns: list<string>, indexes: list<string>, foreign: list<string>}|null>}|null $note What write() stored. */
        $note = json_decode((string) @file_get_contents($this->notePath), true);

        if (! is_array($note)) {
            return;
        }

        if (! in_array($note['migration'], $this->migrator->getRepository()->getRan(), true)) {
            $this->undo($note);
        }

        $this->forget();
    }

    /**
     * @return array{migration: string, tables: array<string, array{columns: list<string>, indexes: list<string>, foreign: list<string>}|null>}
     */
    private function write(string $name, string $path): array
    {
        preg_match_all("/Schema::(?:create|table)\(\s*'([^']+)'/", (string) file_get_contents($path), $matches);

        $tables = [];

        foreach (array_unique($matches[1]) as $table) {
            $tables[$table] = Schema::hasTable($table) ? $this->shape($table) : null;
        }

        $note = ['migration' => $name, 'tables' => $tables];

        file_put_contents($this->notePath.'.tmp', (string) json_encode($note));
        rename($this->notePath.'.tmp', $this->notePath);

        return $note;
    }

    /**
     * @return array{columns: list<string>, indexes: list<string>, foreign: list<string>}
     */
    private function shape(string $table): array
    {
        return [
            'columns' => array_values(Schema::getColumnListing($table)),
            'indexes' => array_column(Schema::getIndexes($table), 'name'),
            'foreign' => array_column(Schema::getForeignKeys($table), 'name'),
        ];
    }

    /**
     * Remove what is there now and wasn't when the note was written. Every
     * part compares with the database again, so this can be cut and repeated.
     *
     * @param  array{migration: string, tables: array<string, array{columns: list<string>, indexes: list<string>, foreign: list<string>}|null>}  $note
     */
    private function undo(array $note): void
    {
        $kept = array_filter($note['tables'], fn (?array $before) => $before !== null);

        Schema::disableForeignKeyConstraints();

        try {
            foreach (['foreign', 'indexes', 'columns'] as $part) {
                foreach ($kept as $table => $before) {
                    if (! Schema::hasTable($table)) {
                        continue;
                    }

                    foreach (array_diff($this->shape($table)[$part], $before[$part]) as $name) {
                        Schema::table($table, fn (Blueprint $blueprint) => match (true) {
                            $part === 'foreign' => $blueprint->dropForeign($name),
                            $part === 'columns' => $blueprint->dropColumn($name),
                            $name === 'primary' => $blueprint->dropPrimary(),
                            default => $blueprint->dropIndex($name),
                        });
                    }
                }
            }

            foreach (array_keys(array_diff_key($note['tables'], $kept)) as $table) {
                Schema::dropIfExists($table);
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function forget(): void
    {
        @unlink($this->notePath);
    }
}
