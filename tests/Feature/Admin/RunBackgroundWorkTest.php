<?php

namespace Tests\Feature\Admin;

use App\Models\TickRun;
use App\Models\User;
use App\StarDust\TickPause;
use App\StarDust\TickRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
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
