<?php

namespace Tests\Feature\Admin;

use App\Models\Site;
use App\Models\TickRun;
use App\Models\User;
use App\Sites\CurrentSite;
use App\StarDust\QueuedWork;
use App\StarDust\TickPause;
use App\StarDust\TickRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RuntimeException;
use StarDust\Daemon\PidFileGuard;
use Tests\TestCase;

class RunBackgroundWorkTest extends TestCase
{
    use RefreshDatabase;

    private ?User $owner = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('stardust:bootstrap')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        app(TickPause::class)->resume();

        parent::tearDown();
    }

    public function test_only_the_install_owner_may_start_it(): void
    {
        $this->post(route('admin.health.run'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create())
            ->post(route('admin.health.run'))
            ->assertForbidden();

        $this->assertSame(0, TickRun::count());
    }

    public function test_it_runs_one_round_and_says_it_is_done(): void
    {
        $this->press()->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Done. Nothing is left waiting.']);

        $run = TickRun::sole();
        $this->assertSame('manual', $run->trigger);
        $this->assertSame('idle', $run->stop_reason);
    }

    public function test_a_run_by_hand_leaves_the_warning_about_the_schedule(): void
    {
        $this->press();

        $this->get(route('admin.health'))->assertInertia(fn (Assert $page) => $page
            ->where('tick.stale', true)
            ->where('tick.minutesSinceLast', null)
            ->where('tick.recent.0.trigger', 'manual'));
    }

    public function test_nothing_new_starts_while_another_run_holds_the_lock(): void
    {
        $lock = PidFileGuard::tryAcquire(config()->string('stardust.pid_dir'), 'watcher');
        $this->assertNotNull($lock);

        try {
            $this->press()->assertInertiaFlash('toast.message', 'Background work is already running, so nothing new was started.');
        } finally {
            $lock->release();
        }

        $this->assertSame('lock_contended', TickRun::sole()->stop_reason);
        $this->assertSame(0, TickRun::sole()->rounds);
    }

    public function test_it_says_when_an_update_has_paused_the_work(): void
    {
        app(TickPause::class)->pause('update');

        $this->press()->assertInertiaFlash('toast.type', 'warning');
    }

    public function test_it_says_when_there_is_more_to_do(): void
    {
        $this->runnerReturns(['stop_reason' => 'budget_spent']);

        $this->press()->assertInertiaFlash('toast.message', 'There is still more to do. Press the button again to carry on.');
    }

    public function test_a_failure_gives_a_reason_and_keeps_the_exception_to_itself(): void
    {
        $this->runnerReturns(['error' => 'Illuminate\Database\QueryException: SQLSTATE[HY000] select secret']);

        $this->press()->assertInertiaFlash('toast', [
            'type' => 'error',
            'message' => 'Background work failed because the database reported a problem. The full message is in the list of recent runs.',
        ]);

        $this->runnerReturns(['error' => 'RuntimeException: /home/owner/secret']);

        $this->press()->assertInertiaFlash('toast.message', 'Background work failed because something went wrong on the server. The full message is in the list of recent runs.');
    }

    public function test_the_server_profile_has_nothing_to_start(): void
    {
        config(['stardust.profile' => 'server']);

        $this->press()->assertStatus(409);

        $this->assertSame(0, TickRun::count());
    }

    public function test_it_is_rate_limited(): void
    {
        $this->runnerReturns(['stop_reason' => 'idle']);

        for ($i = 0; $i < 6; $i++) {
            $this->press()->assertRedirect();
        }

        $this->press()->assertTooManyRequests();
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_it_works_through_queued_jobs_and_a_failing_one_does_not_fail_the_run(): void
    {
        config(['queue.default' => 'database']);
        NotesTheSite::$seen = [];
        dispatch(new Throws);
        dispatch(new NotesTheSite);

        $this->press()->assertInertiaFlash('toast.type', 'success');

        // A job has no current site, as when cron runs it.
        $this->assertSame([false], NotesTheSite::$seen);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertNull(TickRun::sole()->error);
    }

    public function test_the_secret_address_works_through_queued_jobs_too(): void
    {
        config(['queue.default' => 'database', 'stardust.tick.secret' => 'correct-horse']);
        NotesTheSite::$seen = [];
        dispatch(new NotesTheSite);

        $this->get('/_system/tick?key=correct-horse')->assertOk()->assertJson(['ok' => true]);

        $this->assertCount(1, NotesTheSite::$seen);
    }

    public function test_queued_jobs_wait_while_another_worker_is_on_them(): void
    {
        config(['queue.default' => 'database']);
        NotesTheSite::$seen = [];
        dispatch(new NotesTheSite);
        $lock = Cache::lock(QueuedWork::LOCK, 60);
        $this->assertTrue($lock->get());

        try {
            $this->press()->assertInertiaFlash('toast.message', 'There is still more to do. Press the button again to carry on.');
            $this->artisan('schedule:run')->assertSuccessful();
        } finally {
            $lock->release();
        }

        $this->assertSame([], NotesTheSite::$seen);
        $this->artisan('schedule:run')->assertSuccessful();
        $this->assertCount(1, NotesTheSite::$seen);
    }

    public function test_a_job_past_the_time_finishes_and_no_further_one_starts(): void
    {
        config(['queue.default' => 'database']);
        NotesTheSite::$seen = [];
        dispatch(new NotesTheSite(seconds: 2));
        dispatch(new NotesTheSite);

        app(QueuedWork::class)->run(1);

        $this->assertCount(1, NotesTheSite::$seen);
        $this->assertSame(1, app(QueuedWork::class)->waiting());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_request_keeps_its_site_and_starts_nothing_with_little_time_left(): void
    {
        config(['queue.default' => 'database']);
        $site = Site::create(['name' => 'Kept', 'domains' => ['kept.test']]);
        app(CurrentSite::class)->set($site);
        NotesTheSite::$seen = [];
        dispatch(new NotesTheSite);

        app(QueuedWork::class)->runInRequest(4);
        $this->assertSame([], NotesTheSite::$seen);

        app(QueuedWork::class)->runInRequest(10);
        $this->assertSame([false], NotesTheSite::$seen);
        $this->assertTrue($site->is(app(CurrentSite::class)->get()));
    }

    private function press()
    {
        $this->owner ??= User::factory()->installOwner()->create();

        return $this->actingAs($this->owner)
            ->post(route('admin.health.run'));
    }

    /**
     * @param  array<string, string>  $outcome
     */
    private function runnerReturns(array $outcome): void
    {
        $this->mock(TickRunner::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')
            ->andReturn(new TickRun($outcome)));
    }
}

class NotesTheSite implements ShouldQueue
{
    use Queueable;

    /**
     * Whether there was a current site, once for each job that ran.
     *
     * @var list<bool>
     */
    public static array $seen = [];

    public function __construct(private readonly int $seconds = 0) {}

    public function handle(): void
    {
        sleep($this->seconds);
        self::$seen[] = app(CurrentSite::class)->has();
    }
}

class Throws implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        throw new RuntimeException('This job always fails.');
    }
}
