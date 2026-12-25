<?php

namespace Tests\Unit\Update;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Some hosts switch functions off in php.ini, which only a new PHP process
 * can imitate.
 */
class DisabledFunctionsTest extends TestCase
{
    private const CHILD = <<<'PHP'
        <?php

        [, $app, $work, $step] = $argv;

        require $app.'/vendor/autoload.php';

        $laravel = require $app.'/bootstrap/app.php';
        $laravel->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        config(['logging.default' => 'null']);
        Illuminate\Support\Facades\Http::fake(fn () => Illuminate\Support\Facades\Http::response('', 404));

        file_put_contents($work.'/state.json', json_encode([
            'format' => App\Update\Updater::FORMAT,
            'status' => 'running',
            'mode' => 'update',
            'step' => $step,
            'to' => ['version' => '1.1.0', 'zip' => 'https://example.com/release.zip', 'sha256' => str_repeat('a', 64)],
            'extracted' => 0,
        ]));

        $updater = new App\Update\Updater($work.'/root', $work, $laravel->make(App\StarDust\TickPause::class), $laravel->make(App\Update\MigrationRunner::class));

        echo json_encode($updater->step()['state']);
        PHP;

    private string $work;

    protected function setUp(): void
    {
        parent::setUp();

        $this->work = sys_get_temp_dir().'/starsystem-disabled-'.bin2hex(random_bytes(6));
        mkdir($this->work, 0775, true);
        file_put_contents($this->work.'/child.php', self::CHILD);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->work.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->work);

        parent::tearDown();
    }

    #[TestWith(['extract', 'changed on disk'])]
    #[TestWith(['download', '404'])]
    public function test_a_step_runs_with_the_functions_switched_off(string $step, string $error): void
    {
        $process = new Process([
            PHP_BINARY, '-d', 'disable_functions=set_time_limit,disk_free_space',
            $this->work.'/child.php', dirname(__DIR__, 3), $this->work, $step,
        ]);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());

        $state = json_decode($process->getOutput(), true);

        $this->assertSame('failed', $state['status'] ?? null, $process->getOutput());
        $this->assertStringContainsString($error, (string) $state['error']);
    }
}
