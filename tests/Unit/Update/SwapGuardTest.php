<?php

namespace Tests\Unit\Update;

use App\Update\Files;
use App\Update\FileSwap;
use App\Update\SwapJournal;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The guard as a request meets it: a new PHP process that loads nothing but
 * the maintenance file, against folders standing in for a swap the host cut
 * off.
 */
class SwapGuardTest extends TestCase
{
    private const UNITS = ['app', 'public/build', 'public/index.php', 'vendor'];

    private const ADDED = ['public/build'];

    private const FILES = [
        'app/App.php',
        'public/index.php',
        'vendor/autoload.php',
    ];

    private string $base;

    private string $root;

    private string $work;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/starsystem-guard-'.bin2hex(random_bytes(6));
        $this->root = "{$this->base}/root";
        $this->work = "{$this->base}/work";

        foreach (self::FILES as $file) {
            $this->write("{$this->root}/{$file}", 'old');
            $this->write("{$this->work}/staging/starsystem/{$file}", 'new');
        }

        $this->write("{$this->work}/staging/starsystem/public/build/app.js", 'new');
        $this->write("{$this->base}/request.php", '<?php require $argv[1]; echo "booted";');
    }

    protected function tearDown(): void
    {
        Files::remove($this->base);

        parent::tearDown();
    }

    /**
     * Where the request that was swapping got to before the host killed it.
     */
    #[TestWith(['nothing'])]
    #[TestWith(['folder moved away'])]
    #[TestWith(['one folder swapped'])]
    #[TestWith(['file backup half written'])]
    #[TestWith(['file backed up'])]
    #[TestWith(['everything'])]
    public function test_a_cut_swap_is_finished(string $point): void
    {
        $this->journal('new');
        $this->cutAt($point);

        $this->assertStringContainsString('being updated', $this->request());
        $this->assertFiles('new');
        $this->assertSame('new', file_get_contents("{$this->root}/public/build/app.js"));
        $this->assertFileDoesNotExist("{$this->work}/swap.json");
    }

    #[TestWith(['nothing'])]
    #[TestWith(['folder moved away'])]
    #[TestWith(['one folder swapped'])]
    #[TestWith(['file backup half written'])]
    #[TestWith(['file backed up'])]
    #[TestWith(['everything'])]
    public function test_a_cut_undo_is_finished(string $point): void
    {
        $this->journal('old');
        $this->cutAt($point);

        $this->assertStringContainsString('being updated', $this->request());
        $this->assertFiles('old');
        $this->assertFileDoesNotExist("{$this->root}/public/build/app.js");
        $this->assertFileDoesNotExist("{$this->work}/swap.json");
    }

    public function test_a_swap_that_cannot_finish_is_undone(): void
    {
        $this->journal('new');
        $this->write("{$this->work}/backup/public/index.php", 'stale');

        $this->request();

        $this->assertFiles('old');
        $this->assertFileDoesNotExist("{$this->work}/swap.json");
    }

    public function test_it_waits_while_the_updater_holds_the_lock(): void
    {
        $this->journal('new');
        $lock = fopen("{$this->work}/lock", 'c');
        flock($lock, LOCK_EX);

        $this->assertStringContainsString('"message"', $this->request(['HTTP_ACCEPT' => 'application/json']));
        $this->assertFiles('old');
        $this->assertFileExists("{$this->work}/swap.json");

        flock($lock, LOCK_UN);
        fclose($lock);
    }

    public function test_without_a_journal_the_request_carries_on(): void
    {
        $this->journal('new');
        unlink("{$this->work}/swap.json");

        $this->assertSame('booted', $this->request());
        $this->assertFiles('old');
    }

    public function test_a_try_at_the_step_is_counted_while_the_version_is_on_trial(): void
    {
        $this->swapped(tries: 0);

        $this->assertSame('booted', $this->step());
        $this->assertSame('1', file_get_contents("{$this->work}/trial"));
        $this->assertFiles('new');
    }

    public function test_a_version_that_keeps_failing_is_undone(): void
    {
        $this->swapped(tries: 3);

        $this->assertStringContainsString('being updated', $this->step());
        $this->assertFiles('old');
        $this->assertFileDoesNotExist("{$this->work}/trial");
        $this->assertFileDoesNotExist("{$this->work}/swap.json");

        $state = json_decode((string) file_get_contents("{$this->work}/state.json"), true);
        $this->assertSame('rollback', $state['mode']);
        $this->assertSame('restore', $state['step']);
        $this->assertStringContainsString('1.1.0', $state['error']);
    }

    public function test_other_requests_are_not_counted(): void
    {
        $this->swapped(tries: 3);

        $this->assertSame('booted', $this->request(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/updates/step']));
        $this->assertSame('booted', $this->request(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));
        $this->assertSame('3', file_get_contents("{$this->work}/trial"));
        $this->assertFiles('new');
    }

    public function test_the_hook_is_added_once_and_keeps_what_the_maintenance_file_held(): void
    {
        $this->write("{$this->base}/maintenance.php", "<?php\n\necho 'down';\n");

        $this->journal('new');
        $this->journal('old');

        $source = (string) file_get_contents("{$this->base}/maintenance.php");
        $this->assertSame(1, substr_count($source, 'require $guard;'));
        $this->assertStringContainsString("echo 'down';", $source);
    }

    /**
     * A swap that finished, with its new version still on trial.
     */
    private function swapped(int $tries): void
    {
        $this->journal('new');
        $this->cutAt('everything');
        unlink("{$this->work}/swap.json");
        file_put_contents("{$this->work}/trial", (string) $tries);
        file_put_contents("{$this->work}/state.json", json_encode([
            'format' => 1, 'status' => 'running', 'mode' => 'update', 'step' => 'migrate',
            'to' => ['version' => '1.1.0'], 'units' => self::UNITS, 'added' => self::ADDED,
        ]));
    }

    private function step(): string
    {
        return $this->request(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/cms/admin/updates/step?x=1']);
    }

    private function journal(string $to): void
    {
        $journal = new SwapJournal($this->root, $this->work, "{$this->base}/maintenance.php");
        $journal->install();
        $journal->open($to, self::UNITS, self::ADDED);
    }

    private function cutAt(string $point): void
    {
        $swap = new FileSwap($this->root, "{$this->work}/staging/starsystem", "{$this->work}/backup");

        match ($point) {
            'nothing' => null,
            'folder moved away' => $this->moveAway('app'),
            'one folder swapped' => $swap->apply(['app']),
            'file backup half written' => [$swap->apply(['app', 'public/build']), $this->write("{$this->work}/backup/public/index.php.part", 'o')],
            'file backed up' => [$swap->apply(['app', 'public/build']), $this->write("{$this->work}/backup/public/index.php", 'old')],
            'everything' => $swap->apply(self::UNITS),
        };
    }

    private function moveAway(string $unit): void
    {
        mkdir("{$this->work}/backup", 0775, true);
        rename("{$this->root}/{$unit}", "{$this->work}/backup/{$unit}");
    }

    /**
     * @param  array<string, string>  $env
     */
    private function request(array $env = []): string
    {
        $process = new Process([PHP_BINARY, "{$this->base}/request.php", "{$this->base}/maintenance.php"], env: $env);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());

        return $process->getOutput();
    }

    private function assertFiles(string $version): void
    {
        foreach (self::FILES as $file) {
            $this->assertSame($version, file_get_contents("{$this->root}/{$file}"), $file);
        }
    }

    private function write(string $path, string $content): void
    {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, $content);
    }
}
