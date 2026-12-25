<?php

namespace Tests\Feature\Update;

use App\StarDust\StarDustService;
use App\StarDust\TickPause;
use App\Update\MigrationRunner;
use App\Update\OwnerFiles;
use App\Update\Release;
use App\Update\UpdateException;
use App\Update\Updater;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Events\MaintenanceModeEnabled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * The step machine against a synthetic install: a root/ and work/ folder
 * standing in for the real ones, never this repository's own files.
 *
 * Because everything here runs in one PHP process, a step such as
 * bootstrap() that in production only runs after the new code has taken
 * over instead runs against this test's own, already-loaded app. That
 * still exercises the state machine, the file swap and the rollback
 * faithfully; it just can't prove the new PHP code itself would have run.
 * Only an update on a real host shows that.
 */
class UpdaterTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $root;

    private string $work;

    /**
     * The Range header of each request slice() answered.
     *
     * @var list<string|null>
     */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('stardust:bootstrap')->assertSuccessful();

        $this->base = sys_get_temp_dir().'/starsystem-updater-'.bin2hex(random_bytes(6));
        $this->root = "{$this->base}/root";
        $this->work = "{$this->base}/work";

        mkdir($this->root, 0775, true);
        $this->write($this->root, 'VERSION', "1.0.0\n");
        $this->write($this->root, 'app/App.php', '<?php // old');
        $this->write($this->root, 'public/index.php', '<?php // old front controller');
        $this->write($this->root, 'storage/logs/laravel.log', 'kept, never touched');
    }

    protected function tearDown(): void
    {
        // Defensive: a failed assertion mid-test must not leave the real
        // app paused or the real site down for whatever test runs next in
        // this process.
        app(TickPause::class)->resume();

        if (app()->isDownForMaintenance()) {
            Artisan::call('up');
        }

        $this->removeDir($this->base);

        // Making a table ends the test's transaction, so these two would
        // outlast it.
        DB::prohibitDestructiveCommands(false);
        Schema::dropIfExists('ss_update_probe');
        DB::table('migrations')->where('migration', '2026_12_31_000000_create_ss_update_probe_table')->delete();

        parent::tearDown();
    }

    public function test_a_full_update_replaces_files_migrates_and_comes_back_up(): void
    {
        Http::fake(['https://example.com/starsystem-1.1.0.zip' => Http::response($this->releaseZip('1.1.0'))]);

        $updater = $this->updater();
        $state = $updater->start($this->release('1.1.0'));

        $this->assertSame('running', $state['status']);
        $this->assertFalse(app()->isDownForMaintenance());

        $this->drive($updater);

        $final = $updater->state();
        $this->assertSame('done', $final['status']);
        $this->assertSame('update', $final['mode']);
        $this->assertNull($final['step']);
        $this->assertNotNull($final['finished_at']);

        $this->assertSame("1.1.0\n", file_get_contents("{$this->root}/VERSION"));
        $this->assertSame('<?php // new', file_get_contents("{$this->root}/app/App.php"));
        $this->assertSame('kept, never touched', file_get_contents("{$this->root}/storage/logs/laravel.log"));

        // The previous version's files are kept in backup/, not thrown away.
        $this->assertSame('<?php // old', file_get_contents("{$this->work}/backup/app/App.php"));

        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertFalse(app(TickPause::class)->active());
        $this->assertDirectoryDoesNotExist("{$this->work}/staging");
    }

    public function test_starting_an_update_leaves_the_feed_record_beside_the_work_folder(): void
    {
        mkdir($this->work, 0775, true);
        file_put_contents("{$this->work}/left-by-an-earlier-update", 'x');
        file_put_contents("{$this->base}/update-feed-seen.json", '{}');

        $this->updater()->start($this->release('1.1.0'));

        $this->assertFileDoesNotExist("{$this->work}/left-by-an-earlier-update");
        $this->assertFileExists("{$this->base}/update-feed-seen.json");
    }

    public function test_a_download_that_fails_its_checksum_changes_nothing(): void
    {
        Http::fake(['https://example.com/starsystem-1.1.0.zip' => Http::response('not the real zip')]);

        $updater = $this->updater();
        $release = new Release('1.1.0', 'https://example.com/starsystem-1.1.0.zip', str_repeat('a', 64));
        $updater->start($release);

        $this->drive($updater);

        $final = $updater->state();
        $this->assertSame('failed', $final['status']);
        $this->assertSame('download', $final['failed_step']);
        $this->assertStringContainsString('checksum', $final['error']);

        // Nothing was touched: no pause, no maintenance, no file changes.
        $this->assertSame("1.0.0\n", file_get_contents("{$this->root}/VERSION"));
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertFalse(app(TickPause::class)->active());
    }

    public function test_a_swap_that_cannot_proceed_is_rolled_back(): void
    {
        Http::fake(['https://example.com/starsystem-1.1.0.zip' => Http::response($this->releaseZip('1.1.0'))]);

        $updater = $this->updater();
        $updater->start($this->release('1.1.0'));

        // Run the steps that only prepare, then sabotage the swap: a
        // leftover backup for one of the units, as a crashed earlier
        // update might leave, which FileSwap refuses to overwrite.
        while (in_array($updater->state()['step'], ['download', 'extract', 'check', 'pause'], true)) {
            $updater->step();
        }

        $this->assertSame('swap', $updater->state()['step']);
        $this->write($this->work, 'backup/app/App.php', 'stale');

        $this->drive($updater);

        $final = $updater->state();
        $this->assertSame('rolled_back', $final['status']);
        $this->assertStringContainsString('backup', $final['error']);

        $this->assertSame("1.0.0\n", file_get_contents("{$this->root}/VERSION"));
        $this->assertSame('<?php // old', file_get_contents("{$this->root}/app/App.php"));
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertFalse(app(TickPause::class)->active());
        $this->assertDirectoryDoesNotExist("{$this->work}/backup");
    }

    public function test_a_pause_cut_after_the_site_went_down_still_brings_it_up(): void
    {
        Http::fake(['https://example.com/starsystem-1.1.0.zip' => Http::response($this->releaseZip('1.1.0'))]);

        $updater = $this->updater();
        $updater->start($this->release('1.1.0'));
        $this->stepUntil($updater, 'pause');

        // What a request killed right after `down` leaves behind.
        $state = $updater->state();
        $state['was_down'] = false;
        $state['secret'] = 'a-secret-from-the-first-try';
        file_put_contents("{$this->work}/state.json", json_encode($state));
        Artisan::call('down', ['--secret' => $state['secret']]);

        $this->drive($updater);

        $this->assertSame('done', $updater->state()['status']);
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_the_pause_is_on_disk_before_the_site_goes_down(): void
    {
        Http::fake(['https://example.com/starsystem-1.1.0.zip' => Http::response($this->releaseZip('1.1.0'))]);

        $updater = $this->updater();
        $updater->start($this->release('1.1.0'));
        $this->stepUntil($updater, 'pause');

        $saved = null;
        Event::listen(MaintenanceModeEnabled::class, function () use ($updater, &$saved) {
            $saved = $updater->state();
        });

        $updater->step();

        $this->assertFalse($saved['was_down']);
        $this->assertSame(40, strlen((string) $saved['secret']));
    }

    public function test_an_update_that_fails_after_migrating_is_undone_in_production(): void
    {
        DB::prohibitDestructiveCommands(true);

        $migrations = "{$this->base}/migrations";
        $this->write($migrations, '2026_12_31_000000_create_ss_update_probe_table.php', <<<'PHP'
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Support\Facades\Schema;

            return new class extends Migration
            {
                public function up(): void
                {
                    Schema::create('ss_update_probe', fn ($table) => $table->id());
                }

                public function down(): void
                {
                    Schema::dropIfExists('ss_update_probe');
                }
            };
            PHP);
        app('migrator')->path($migrations);

        Http::fake(['https://example.com/starsystem-1.1.0.zip' => Http::response($this->releaseZip('1.1.0'))]);

        $updater = $this->updater();
        $updater->start($this->release('1.1.0'));
        $this->stepUntil($updater, 'bootstrap');

        $this->mock(StarDustService::class)->shouldReceive('bootstrap')->andThrow(new RuntimeException('No room left.'));
        $this->drive($updater);

        $final = $updater->state();
        $this->assertSame('rolled_back', $final['status']);
        $this->assertTrue($final['database_changed']);
        $this->assertSame('<?php // old', file_get_contents("{$this->root}/app/App.php"));
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertFalse(app(TickPause::class)->active());
        $this->assertTrue(Schema::hasTable('ss_update_probe'));
    }

    public function test_a_failed_swap_is_undone_in_the_same_request(): void
    {
        Http::fake(['https://example.com/starsystem-1.1.0.zip' => Http::response($this->releaseZip('1.1.0'))]);

        $updater = $this->updater();
        $updater->start($this->release('1.1.0'));
        $this->stepUntil($updater, 'swap');
        $this->write($this->work, 'backup/public/index.php', 'stale');

        $updater->step();

        $this->assertSame('rollback', $updater->state()['mode']);
        $this->assertSame('<?php // old', file_get_contents("{$this->root}/app/App.php"));
        $this->assertSame('<?php // old front controller', file_get_contents("{$this->root}/public/index.php"));
        $this->assertFileDoesNotExist("{$this->work}/swap.json");
    }

    public function test_files_the_owner_changed_are_kept_and_reported(): void
    {
        $theme = '{"name":"Default","version":"1.0.0","requires":{"starsystem":"^1.0"}}';
        $zip = $this->ownerZip();
        $this->install($theme, shipped: $theme);
        $this->write($this->root, 'public/robots.txt', 'mine');
        $this->write($this->root, 'themes/default/views/home.blade.php', 'mine');
        Http::fake(['https://example.com/*' => Http::response($zip)]);

        $updater = $this->updater();
        $updater->start(new Release('1.1.0', 'https://example.com/starsystem-1.1.0.zip', hash('sha256', $zip)));
        $this->drive($updater);

        $state = $updater->state();
        $this->assertSame('done', $state['status']);
        $this->assertSame(['public/robots.txt', 'themes/default'], $state['kept']);
        $this->assertSame('mine', file_get_contents("{$this->root}/public/robots.txt"));
        $this->assertSame('mine', file_get_contents("{$this->root}/themes/default/views/home.blade.php"));
        $this->assertSame('new icon', file_get_contents("{$this->root}/public/favicon.svg"));
        $this->assertSame('new robots', file_get_contents("{$this->work}/new/public/robots.txt"));
        $this->assertSame('new home', file_get_contents("{$this->work}/new/themes/default/views/home.blade.php"));
    }

    public function test_the_hosts_htaccess_block_survives(): void
    {
        $block = "# BEGIN cPanel\nAddHandler ea-php83 .php\n# END cPanel";
        $path = "{$this->base}/htaccess.zip";
        file_put_contents($path, $this->releaseZip('1.1.0'));
        $archive = new ZipArchive;
        $archive->open($path);
        $archive->addFromString('starsystem/.htaccess', "new rules\n");
        $archive->close();
        $zip = (string) file_get_contents($path);

        $this->write($this->root, '.htaccess', "old rules\n");
        $this->write($this->root, OwnerFiles::MANIFEST, (string) json_encode(OwnerFiles::manifest($this->root)));
        $this->write($this->root, '.htaccess', "old rules\n\n{$block}\n");
        Http::fake(['https://example.com/*' => Http::response($zip)]);

        $updater = $this->updater();
        $updater->start(new Release('1.1.0', 'https://example.com/starsystem-1.1.0.zip', hash('sha256', $zip)));
        $this->drive($updater);

        $this->assertSame('done', $updater->state()['status']);
        $this->assertSame("new rules\n\n{$block}\n", file_get_contents("{$this->root}/.htaccess"));
    }

    public function test_a_changed_default_theme_that_is_too_old_is_set_aside(): void
    {
        $zip = $this->ownerZip();
        $this->install('{"name":"Mine","version":"1.0.0","requires":{"starsystem":"~1.0.0"}}', shipped: 'something else');
        Http::fake(['https://example.com/*' => Http::response($zip)]);

        $updater = $this->updater();
        $updater->start(new Release('1.1.0', 'https://example.com/starsystem-1.1.0.zip', hash('sha256', $zip)));
        $this->drive($updater);

        $state = $updater->state();
        $this->assertSame(['themes/default' => 'themes/default-before-1-1-0'], $state['set_aside']);
        $this->assertSame([], $state['kept']);
        $this->assertStringContainsString('^1.0', (string) file_get_contents("{$this->root}/themes/default/theme.json"));
        $this->assertStringContainsString('Mine', (string) file_get_contents("{$this->root}/themes/default-before-1-1-0/theme.json"));
    }

    public function test_it_is_set_aside_too_when_the_release_left_the_default_theme_alone(): void
    {
        $zip = $this->ownerZip();

        foreach (['theme.json' => '{"name":"Default","version":"1.0.0","requires":{"starsystem":"^1.0"}}', 'views/home.blade.php' => 'new home'] as $file => $content) {
            $this->write($this->root, "themes/default/{$file}", $content);
        }

        $this->write($this->root, OwnerFiles::MANIFEST, (string) json_encode(OwnerFiles::manifest($this->root)));
        $this->write($this->root, 'themes/default/theme.json', '{"name":"Mine","version":"1.0.0","requires":{"starsystem":"~1.0.0"}}');
        Http::fake(['https://example.com/*' => Http::response($zip)]);

        $updater = $this->updater();
        $updater->start(new Release('1.1.0', 'https://example.com/starsystem-1.1.0.zip', hash('sha256', $zip)));
        $this->drive($updater);

        $this->assertSame(['themes/default' => 'themes/default-before-1-1-0'], $updater->state()['set_aside']);
        $this->assertStringContainsString('^1.0', (string) file_get_contents("{$this->root}/themes/default/theme.json"));
        $this->assertStringContainsString('Mine', (string) file_get_contents("{$this->root}/themes/default-before-1-1-0/theme.json"));
    }

    /**
     * An installed 1.0.0 with the files an owner may edit, and the manifest
     * its release would have recorded for them.
     */
    private function install(string $theme, string $shipped): void
    {
        foreach (['public/robots.txt' => 'old robots', 'public/favicon.svg' => 'old icon', 'themes/default/theme.json' => $shipped, 'themes/default/views/home.blade.php' => 'old home'] as $file => $content) {
            $this->write($this->root, $file, $content);
        }

        $this->write($this->root, OwnerFiles::MANIFEST, (string) json_encode(OwnerFiles::manifest($this->root)));
        $this->write($this->root, 'themes/default/theme.json', $theme);
    }

    private function ownerZip(): string
    {
        $path = "{$this->base}/owner.zip";
        file_put_contents($path, $this->releaseZip('1.1.0'));
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('starsystem/public/robots.txt', 'new robots');
        $zip->addFromString('starsystem/public/favicon.svg', 'new icon');
        $zip->addFromString('starsystem/themes/default/theme.json', '{"name":"Default","version":"1.0.0","requires":{"starsystem":"^1.0"}}');
        $zip->addFromString('starsystem/themes/default/views/home.blade.php', 'new home');
        $zip->close();

        return (string) file_get_contents($path);
    }

    public function test_the_pause_waits_for_a_running_queued_job(): void
    {
        config(['queue.default' => 'database']);
        Http::fake(['https://example.com/starsystem-1.1.0.zip' => Http::response($this->releaseZip('1.1.0'))]);

        $updater = $this->updater();
        $updater->start($this->release('1.1.0'));
        $this->stepUntil($updater, 'pause');
        $job = DB::table('jobs')->insertGetId(['queue' => 'default', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => time(), 'available_at' => time(), 'created_at' => time()]);

        $updater->step();

        $this->assertSame('pause', $updater->state()['step']);
        $this->assertFalse(app()->isDownForMaintenance());

        // Left by a worker that died long ago.
        DB::table('jobs')->where('id', $job)->update(['reserved_at' => time() - 3600]);
        $updater->step();

        $this->assertSame('swap', $updater->state()['step']);
    }

    public function test_starting_an_older_or_equal_version_is_refused(): void
    {
        $updater = $this->updater();

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('already up to date');

        $updater->start($this->release('1.0.0'));
    }

    public function test_starting_with_modules_from_composer_is_refused(): void
    {
        $this->write($this->root, 'vendor/composer/installed.php', "<?php return ['versions' => ['acme/events' => ['type' => 'starsystem-module', 'install_path' => __DIR__.'/../acme/events']]];");
        $updater = $this->updater();

        try {
            $updater->start($this->release('1.1.0'));
            $this->fail('The update started.');
        } catch (UpdateException $e) {
            $this->assertStringContainsString('(acme/events)', $e->getMessage());
        }

        $this->assertNull($updater->state());
    }

    public function test_starting_while_one_is_already_running_is_refused(): void
    {
        Http::fake(['https://example.com/starsystem-1.1.0.zip' => Http::response($this->releaseZip('1.1.0'))]);

        $updater = $this->updater();
        $updater->start($this->release('1.1.0'));

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('already under way');

        $updater->start($this->release('1.2.0'));
    }

    public function test_the_download_comes_in_slices_across_steps(): void
    {
        $zip = $this->releaseZip('1.1.0');
        Http::fake(fn (Request $request) => $this->slice($request, $zip));

        $updater = $this->updater(slice: 0.0, chunk: 256);
        $updater->start($this->release('1.1.0'));
        $updater->step();

        $state = $updater->state();
        $this->assertSame('download', $state['step']);
        $this->assertSame(256, $state['downloaded']);
        $this->assertSame(strlen($zip), $state['download_size']);
        $this->assertSame(256, filesize("{$this->work}/release.zip.part"));

        $this->drive($updater);

        $this->assertSame('done', $updater->state()['status']);

        $expected = [];

        for ($from = 0; $from < strlen($zip); $from += 256) {
            $expected[] = "bytes={$from}-".($from + 255);
        }

        $this->assertSame($expected, $this->asked);
    }

    public function test_a_step_cut_short_carries_on_from_the_part_file(): void
    {
        $zip = $this->releaseZip('1.1.0');
        Http::fake(fn (Request $request) => $this->slice($request, $zip));

        $updater = $this->updater(chunk: 256);
        $updater->start($this->release('1.1.0'));

        // What a request the host cut short leaves behind.
        $this->write($this->work, 'release.zip.part', substr($zip, 0, 300));

        $this->drive($updater);

        $this->assertSame('done', $updater->state()['status']);
        $this->assertSame('bytes=300-555', $this->asked[0]);
    }

    public function test_a_dropped_connection_is_tried_again(): void
    {
        $zip = $this->releaseZip('1.1.0');
        $calls = 0;

        Http::fake(function (Request $request) use ($zip, &$calls) {
            return ++$calls === 2 ? Http::failedConnection()($request) : $this->slice($request, $zip);
        });

        $updater = $this->updater(slice: 0.0, chunk: 256);
        $updater->start($this->release('1.1.0'));
        $updater->step();
        $updater->step();

        $state = $updater->state();
        $this->assertSame('running', $state['status']);
        $this->assertSame('download', $state['waiting']);
        $this->assertSame(1, $state['download_failures']);
        $this->assertSame(256, $state['downloaded']);

        $this->drive($updater);

        $this->assertSame('done', $updater->state()['status']);
        $this->assertSame('bytes=256-511', $this->asked[1]);
    }

    public function test_a_download_that_keeps_failing_ends_the_update(): void
    {
        Http::fake(['https://example.com/*' => Http::response('busy', 503)]);

        $updater = $this->updater();
        $updater->start($this->release('1.1.0'));

        $this->drive($updater);

        $final = $updater->state();
        $this->assertSame('failed', $final['status']);
        $this->assertSame('download', $final['failed_step']);
        $this->assertStringContainsString('503', $final['error']);
        Http::assertSentCount(3);

        $this->assertFileDoesNotExist("{$this->work}/release.zip.part");
        $this->assertSame("1.0.0\n", file_get_contents("{$this->root}/VERSION"));
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertFalse(app(TickPause::class)->active());
    }

    public function test_a_server_that_ignores_range_sends_the_whole_release(): void
    {
        $zip = $this->releaseZip('1.1.0');
        Http::fake(['https://example.com/*' => Http::response($zip)]);

        $updater = $this->updater(chunk: 256);
        $updater->start($this->release('1.1.0'));
        $this->write($this->work, 'release.zip.part', substr($zip, 0, 100));

        $this->drive($updater);

        $this->assertSame('done', $updater->state()['status']);
        Http::assertSentCount(1);
    }

    public function test_a_part_that_already_holds_the_whole_release_is_kept(): void
    {
        $zip = $this->releaseZip('1.1.0');
        $len = strlen($zip);
        Http::fake(fn (Request $request) => $this->slice($request, $zip));

        $updater = $this->updater(chunk: 256);
        $updater->start($this->release('1.1.0'));

        // A step cut after its last slice, before it could save the size.
        $this->write($this->work, 'release.zip.part', $zip);

        $this->drive($updater);

        $this->assertSame('done', $updater->state()['status']);
        $this->assertSame(["bytes={$len}-".($len + 255)], $this->asked);
    }

    public function test_an_answer_for_another_part_is_refused(): void
    {
        $zip = $this->releaseZip('1.1.0');
        $len = strlen($zip);
        Http::fake(['https://example.com/*' => Http::response('xx', 206, ['Content-Range' => "bytes 0-1/{$len}"])]);

        $updater = $this->updater();
        $updater->start($this->release('1.1.0'));
        $this->write($this->work, 'release.zip.part', substr($zip, 0, 300));

        $this->drive($updater);

        $final = $updater->state();
        $this->assertSame('failed', $final['status']);
        $this->assertStringContainsString('different part', $final['error']);
        $this->assertFileDoesNotExist("{$this->work}/release.zip.part");
    }

    public function test_a_zip_changed_after_download_is_not_unpacked(): void
    {
        Http::fake(['https://example.com/starsystem-1.1.0.zip' => Http::response($this->releaseZip('1.1.0'))]);

        $updater = $this->updater();
        $updater->start($this->release('1.1.0'));
        $updater->step();

        $this->assertSame('extract', $updater->state()['step']);
        file_put_contents("{$this->work}/release.zip", $this->releaseZip('1.2.0'));

        $updater->step();

        $final = $updater->state();
        $this->assertSame('failed', $final['status']);
        $this->assertSame('extract', $final['failed_step']);
        $this->assertStringContainsString('changed on disk', $final['error']);
        $this->assertDirectoryDoesNotExist("{$this->work}/staging");
        $this->assertSame("1.0.0\n", file_get_contents("{$this->root}/VERSION"));
    }

    private function stepUntil(Updater $updater, string $step): void
    {
        for ($i = 0; $i < 50 && $updater->state()['step'] !== $step; $i++) {
            $updater->step();
        }

        $this->assertSame($step, $updater->state()['step']);
    }

    private function drive(Updater $updater, int $max = 50): void
    {
        for ($i = 0; $i < $max; $i++) {
            $state = $updater->state();

            if ($state === null || ! in_array($state['status'], ['running'], true)) {
                return;
            }

            $updater->step();
        }

        $this->fail('The update did not finish within '.$max.' steps.');
    }

    private function updater(float $slice = 30.0, int $chunk = Updater::DOWNLOAD_CHUNK): Updater
    {
        return new Updater($this->root, $this->work, app(TickPause::class), app(MigrationRunner::class), sliceSeconds: $slice, chunkBytes: $chunk);
    }

    private function release(string $version): Release
    {
        return new Release($version, "https://example.com/starsystem-{$version}.zip", (string) hash('sha256', $this->releaseZip($version)));
    }

    /**
     * Answer a request the way GitHub's download servers do: the asked slice
     * with 206, or 416 past the end.
     */
    private function slice(Request $request, string $body): PromiseInterface
    {
        $range = $request->header('Range')[0] ?? null;
        $this->asked[] = $range;
        $length = strlen($body);

        if ($range === null || preg_match('/^bytes=(\d+)-(\d+)$/', $range, $m) !== 1) {
            return Http::response($body);
        }

        $start = (int) $m[1];

        if ($start >= $length) {
            return Http::response('', 416, ['Content-Range' => "bytes */{$length}"]);
        }

        $end = min((int) $m[2], $length - 1);

        return Http::response(substr($body, $start, $end - $start + 1), 206, ['Content-Range' => "bytes {$start}-{$end}/{$length}"]);
    }

    private function releaseZip(string $version): string
    {
        static $cache = [];

        if (isset($cache[$version])) {
            return $cache[$version];
        }

        $path = sys_get_temp_dir().'/starsystem-updater-src-'.bin2hex(random_bytes(6)).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);

        $zip->addFromString('starsystem/VERSION', $version."\n");
        $zip->addFromString('starsystem/artisan', '#!/usr/bin/env php');
        $zip->addFromString('starsystem/index.php', '<?php // front controller');
        $zip->addFromString('starsystem/bootstrap/app.php', '<?php // bootstrap');
        $zip->addFromString('starsystem/vendor/autoload.php', '<?php // new autoloader');
        $zip->addFromString('starsystem/app/App.php', '<?php // new');
        $zip->addFromString('starsystem/public/index.php', '<?php // new front controller');
        $zip->close();

        $contents = (string) file_get_contents($path);
        unlink($path);

        return $cache[$version] = $contents;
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
