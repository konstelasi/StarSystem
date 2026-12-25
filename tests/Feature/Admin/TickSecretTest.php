<?php

namespace Tests\Feature\Admin;

use App\Activity\ActivityAction;
use App\Install\Installation;
use App\Models\Activity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TickSecretTest extends TestCase
{
    use RefreshDatabase;

    private string $env;

    protected function setUp(): void
    {
        parent::setUp();

        // A scratch .env, so renewing never touches the worktree's own.
        $this->env = tempnam(sys_get_temp_dir(), 'starsystem-env');
        file_put_contents($this->env, "STARDUST_TICK_SECRET=old-secret\n");
        $this->app->instance(Installation::class, new Installation($this->env.'.installed', $this->env));
        config(['stardust.tick.secret' => 'old-secret']);
    }

    protected function tearDown(): void
    {
        @unlink($this->env);

        parent::tearDown();
    }

    public function test_only_the_install_owner_sees_the_address_and_renews_it(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('admin.health'))->assertDontSee('old-secret')
            ->assertInertia(fn (Assert $page) => $page->where('schedule', null));
        $this->post(route('admin.health.tick-secret'))->assertForbidden();
    }

    public function test_renewing_replaces_the_secret_and_the_old_one_stops_working(): void
    {
        $this->actingAs(User::factory()->installOwner()->create())
            ->withSession(['auth.password_confirmed_at' => time()]);

        $this->get(route('admin.health'))->assertInertia(fn (Assert $page) => $page
            ->where('schedule.tickUrl', config('app.url').'/_system/tick?key=old-secret'));

        $this->post(route('admin.health.tick-secret'))->assertRedirect();

        $secret = (string) config('stardust.tick.secret');
        $this->assertNotSame('old-secret', $secret);
        $this->assertStringContainsString("STARDUST_TICK_SECRET={$secret}", (string) file_get_contents($this->env));
        $this->get('/_system/tick?key=old-secret')->assertNotFound();
        $this->assertSame(ActivityAction::INSTALL_TICK_RENEWED, Activity::withoutGlobalScopes()->whereNull('tenant_id')->sole()->action);
    }
}
