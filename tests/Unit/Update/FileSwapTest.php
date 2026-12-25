<?php

namespace Tests\Unit\Update;

use App\Update\FileSwap;
use App\Update\UpdateException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * FileSwap against plain temp folders standing in for the install, never
 * against this repository's own files.
 */
class FileSwapTest extends TestCase
{
    private string $root;

    private string $staging;

    private string $backup;

    protected function setUp(): void
    {
        parent::setUp();

        $base = sys_get_temp_dir().'/starsystem-swap-'.bin2hex(random_bytes(6));
        mkdir($base, 0775, true);

        $this->root = "{$base}/root";
        $this->staging = "{$base}/staging";
        $this->backup = "{$base}/backup";

        mkdir($this->root, 0775, true);
        mkdir($this->staging, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir(dirname($this->root));

        parent::tearDown();
    }

    public function test_units_lists_top_level_entries_with_public_expanded_and_storage_excluded(): void
    {
        $this->write($this->staging, 'app/App.php', 'x');
        $this->write($this->staging, 'vendor/autoload.php', 'x');
        $this->write($this->staging, 'public/index.php', 'x');
        $this->write($this->staging, 'public/build/app.js', 'x');
        $this->write($this->staging, 'storage/logs/laravel.log', 'x');

        $units = FileSwap::units($this->staging);

        $this->assertSame(['app', 'public/build', 'public/index.php', 'vendor'], $units);
    }

    #[DataProvider('mergedFolders')]
    public function test_units_split_a_merged_folder_into_one_unit_per_child(string $folder): void
    {
        $this->write($this->staging, "{$folder}/.gitkeep", '');
        $this->write($this->staging, "{$folder}/Example/file.txt", 'x');

        $this->assertSame(["{$folder}/.gitkeep", "{$folder}/Example"], FileSwap::units($this->staging));
    }

    #[DataProvider('mergedFolders')]
    public function test_apply_keeps_an_installed_child_the_release_does_not_ship(string $folder): void
    {
        $this->write($this->root, "{$folder}/Custom/file.txt", 'kept');
        $this->write($this->staging, "{$folder}/.gitkeep", '');

        (new FileSwap($this->root, $this->staging, $this->backup))
            ->apply(FileSwap::units($this->staging));

        $this->assertSame('kept', file_get_contents("{$this->root}/{$folder}/Custom/file.txt"));
        $this->assertFileExists("{$this->root}/{$folder}/.gitkeep");
    }

    #[DataProvider('mergedFolders')]
    public function test_apply_replaces_a_child_the_release_ships_and_restore_brings_it_back(string $folder): void
    {
        $this->write($this->root, "{$folder}/Example/file.txt", 'old');
        $this->write($this->staging, "{$folder}/Example/file.txt", 'new');

        $swap = new FileSwap($this->root, $this->staging, $this->backup);
        $units = FileSwap::units($this->staging);

        $swap->apply($units);

        $this->assertSame('new', file_get_contents("{$this->root}/{$folder}/Example/file.txt"));

        $swap->restore($units);

        $this->assertSame('old', file_get_contents("{$this->root}/{$folder}/Example/file.txt"));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function mergedFolders(): array
    {
        return ['modules' => ['modules'], 'themes' => ['themes']];
    }

    public function test_apply_replaces_live_files_and_keeps_a_backup(): void
    {
        $this->write($this->root, 'app/App.php', 'old');
        $this->write($this->staging, 'app/App.php', 'new');

        (new FileSwap($this->root, $this->staging, $this->backup))->apply(['app']);

        $this->assertSame('new', file_get_contents("{$this->root}/app/App.php"));
        $this->assertSame('old', file_get_contents("{$this->backup}/app/App.php"));
        $this->assertDirectoryDoesNotExist("{$this->staging}/app");
    }

    public function test_apply_adds_a_unit_that_did_not_exist_before(): void
    {
        $this->write($this->staging, 'public/build/app.js', 'new');

        (new FileSwap($this->root, $this->staging, $this->backup))->apply(['public/build']);

        $this->assertSame('new', file_get_contents("{$this->root}/public/build/app.js"));
        $this->assertDirectoryDoesNotExist("{$this->backup}/public/build");
    }

    public function test_additions_are_the_units_with_no_live_counterpart_yet(): void
    {
        $this->write($this->root, 'app/App.php', 'old');

        $swap = new FileSwap($this->root, $this->staging, $this->backup);

        $this->assertSame(['public/build'], $swap->additions(['app', 'public/build']));
    }

    public function test_apply_skips_a_unit_the_release_does_not_ship(): void
    {
        $this->write($this->root, 'public/uploads/photo.jpg', 'kept');

        (new FileSwap($this->root, $this->staging, $this->backup))->apply(['public/uploads']);

        $this->assertSame('kept', file_get_contents("{$this->root}/public/uploads/photo.jpg"));
    }

    public function test_apply_refuses_to_overwrite_an_existing_backup(): void
    {
        $this->write($this->root, 'app/App.php', 'old');
        $this->write($this->staging, 'app/App.php', 'new');
        $this->write($this->backup, 'app/App.php', 'stale backup from a previous, unfinished update');

        $this->expectException(UpdateException::class);

        (new FileSwap($this->root, $this->staging, $this->backup))->apply(['app']);
    }

    public function test_restore_puts_a_replaced_unit_back(): void
    {
        $this->write($this->root, 'app/App.php', 'old');
        $this->write($this->staging, 'app/App.php', 'new');

        $swap = new FileSwap($this->root, $this->staging, $this->backup);
        $swap->apply(['app']);
        $swap->restore(['app']);

        $this->assertSame('old', file_get_contents("{$this->root}/app/App.php"));
        $this->assertFileDoesNotExist("{$this->backup}/app/App.php");
    }

    public function test_restore_removes_a_unit_that_did_not_exist_before(): void
    {
        $this->write($this->staging, 'public/build/app.js', 'new');

        $swap = new FileSwap($this->root, $this->staging, $this->backup);
        $added = $swap->additions(['public/build']);
        $swap->apply(['public/build']);
        $swap->restore(['public/build'], $added);

        $this->assertFileDoesNotExist("{$this->root}/public/build/app.js");
    }

    public function test_restore_after_apply_died_between_the_backup_and_the_move_in(): void
    {
        // Simulates a crash right after the live file was moved to backup/
        // but before staging/ was moved into place: staging/ still holds
        // the new file, backup/ holds the old one, and root/ has neither.
        $this->write($this->staging, 'app/App.php', 'new');
        $this->write($this->backup, 'app/App.php', 'old');

        (new FileSwap($this->root, $this->staging, $this->backup))->restore(['app']);

        $this->assertSame('old', file_get_contents("{$this->root}/app/App.php"));
    }

    public function test_restore_is_safe_to_call_twice(): void
    {
        $this->write($this->root, 'app/App.php', 'old');
        $this->write($this->staging, 'app/App.php', 'new');

        $swap = new FileSwap($this->root, $this->staging, $this->backup);
        $swap->apply(['app']);
        $swap->restore(['app']);
        $swap->restore(['app']);

        $this->assertSame('old', file_get_contents("{$this->root}/app/App.php"));
    }

    public function test_restoring_an_added_unit_is_safe_to_call_twice(): void
    {
        $this->write($this->staging, 'public/build/app.js', 'new');

        $swap = new FileSwap($this->root, $this->staging, $this->backup);
        $added = $swap->additions(['public/build']);
        $swap->apply(['public/build']);
        $swap->restore(['public/build'], $added);
        $swap->restore(['public/build'], $added);

        $this->assertFileDoesNotExist("{$this->root}/public/build/app.js");
    }

    public function test_a_swap_that_was_undone_can_be_applied_again(): void
    {
        $this->write($this->root, 'app/App.php', 'old');
        $this->write($this->staging, 'app/App.php', 'new');
        $this->write($this->root, 'public/index.php', 'old');
        $this->write($this->staging, 'public/index.php', 'new');
        $this->write($this->staging, 'public/build/app.js', 'new');
        $units = ['app', 'public/build', 'public/index.php'];

        $swap = new FileSwap($this->root, $this->staging, $this->backup);
        $added = $swap->additions($units);
        $swap->apply($units);
        $swap->restore($units, $added);
        $swap->apply($units);

        foreach (['app/App.php', 'public/index.php', 'public/build/app.js'] as $file) {
            $this->assertSame('new', file_get_contents("{$this->root}/{$file}"));
        }
    }

    public function test_a_file_is_replaced_without_a_moment_where_it_is_missing(): void
    {
        // What a kill just before the last rename leaves: the live file is
        // still there, beside its backup and the new one.
        $this->write($this->root, 'public/index.php', 'old');
        $this->write($this->backup, 'public/index.php', 'old');
        $this->write($this->staging, 'public/index.php', 'new');

        (new FileSwap($this->root, $this->staging, $this->backup))->apply(['public/index.php']);

        $this->assertSame('new', file_get_contents("{$this->root}/public/index.php"));
        $this->assertSame('old', file_get_contents("{$this->backup}/public/index.php"));
    }

    public function test_restore_finishes_a_file_undo_that_was_cut(): void
    {
        $this->write($this->root, 'public/index.php', 'new');
        $this->write($this->staging, 'public/index.php', 'new');
        $this->write($this->backup, 'public/index.php', 'old');

        (new FileSwap($this->root, $this->staging, $this->backup))->restore(['public/index.php']);

        $this->assertSame('old', file_get_contents("{$this->root}/public/index.php"));
    }

    private function write(string $base, string $relative, string $content): void
    {
        $path = "{$base}/{$relative}";

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, $content);
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = "{$dir}/{$entry}";
            is_dir($path) && ! is_link($path) ? $this->removeDir($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}
