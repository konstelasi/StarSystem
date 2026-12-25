<?php

namespace Tests\Feature\StarDust;

use App\Activity\ActivityAction;
use App\Models\Activity;
use App\Models\TickRun;
use App\Sites\CurrentSite;
use App\StarDust\DailyJobs;
use App\StarDust\TickPause;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

class DailyJobsTest extends TestCase
{
    use CrossSite, RefreshDatabase;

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

    private function expiredRow(): void
    {
        app(CurrentSite::class)->set($this->defaultSite());
        $row = new Activity(['action' => ActivityAction::LOGIN, 'subject_label' => 'old']);
        $row->forceFill(['created_at' => now()->subDays(400)])->save();
    }

    public function test_the_tick_url_runs_the_daily_jobs(): void
    {
        config(['stardust.tick.secret' => 'correct-horse']);
        $this->expiredRow();

        // One job per call, so more calls than there are jobs, and more than
        // the address takes in a minute.
        $this->withoutMiddleware(ThrottleRequests::class);
        for ($i = 0; $i < 10; $i++) {
            $this->get('/_system/tick?key=correct-horse')->assertOk();
        }

        $this->assertSame(0, Activity::withoutGlobalScopes()->count());
    }

    public function test_a_cron_line_at_an_odd_minute_runs_them(): void
    {
        $this->travelTo(now()->setTime(10, 5));
        $this->expiredRow();

        for ($i = 0; $i < 10; $i++) {
            $this->artisan('schedule:run')->assertSuccessful();
        }

        $this->assertSame(0, Activity::withoutGlobalScopes()->count());
    }

    public function test_old_tick_runs_are_pruned(): void
    {
        foreach ([31, 29] as $age) {
            TickRun::create(['trigger' => 'cron', 'started_at' => now()->subDays($age), 'finished_at' => now()->subDays($age)]);
        }

        while (app(DailyJobs::class)->runNext() !== null) {
        }

        $this->assertSame([29], TickRun::all()->map(fn (TickRun $run) => (int) $run->started_at->diffInDays(now()))->all());
    }

    public function test_a_job_runs_once_a_day_and_not_while_paused(): void
    {
        $runs = 0;
        $jobs = new DailyJobs(app(TickPause::class));
        $jobs->add('probe', function () use (&$runs) {
            $runs++;
        });

        app(TickPause::class)->pause('update');
        $this->assertNull($jobs->runNext());

        app(TickPause::class)->resume();
        $this->assertSame('probe', $jobs->runNext());
        $this->assertNull($jobs->runNext());

        $this->travel(1)->days();
        $this->assertSame('probe', $jobs->runNext());
        $this->assertSame(2, $runs);
    }
}
