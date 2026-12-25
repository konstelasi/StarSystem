<?php

namespace Tests\Feature\Admin;

use App\Activity\ActivityAction;
use App\Activity\ActivityDescriber;
use App\Activity\ActivityPruner;
use App\Models\Activity;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use App\Settings\KeepingTimes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

class KeepingTimeTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
    }

    public function test_only_the_install_owner_sets_the_keeping_times()
    {
        $admin = User::factory()->create();
        SiteUser::query()->where('user_id', $admin->id)->update(['role_id' => Role::builtIn(Role::ADMINISTRATOR)->id]);

        $this->actingAs($admin)->put(route('admin.activity.keeping'), ['days' => 1])->assertForbidden();
        $this->actingAs($admin)->put(route('admin.health.trash'), ['days' => 1])->assertForbidden();
    }

    public function test_the_owners_times_replace_the_configured_ones()
    {
        $keeping = app(KeepingTimes::class);
        $owner = User::factory()->create(['is_install_owner' => true]);

        $this->assertSame(365, $keeping->activityDays());
        $this->assertSame(30, $keeping->entryTrashDays());

        $this->actingAs($owner)->put(route('admin.activity.keeping'), ['days' => 10])->assertRedirect(route('admin.activity'));
        $this->actingAs($owner)->put(route('admin.health.trash'), ['days' => 7])->assertRedirect(route('admin.health'));

        $logged = Activity::withoutGlobalScopes()->whereNull('tenant_id')->orderBy('id')->get();
        $this->assertSame(['activity kept for 10 days', 'trash kept for 7 days'], $logged->flatMap(ActivityDescriber::details(...))->all());

        $this->assertSame(10, $keeping->activityDays());
        $this->assertSame(7, $keeping->entryTrashDays());
        $this->assertSame(7, $keeping->fileTrashDays());

        Activity::query()->delete();
        (new Activity(['action' => ActivityAction::LOGIN]))->forceFill(['created_at' => now()->subDays(11)])->save();
        $this->assertSame(1, app(ActivityPruner::class)->prune());

        // Trash needs a time, while the log can be kept for good.
        $this->actingAs($owner)->put(route('admin.health.trash'), ['days' => 0])->assertSessionHasErrors('days');
        $this->actingAs($owner)->put(route('admin.activity.keeping'), ['days' => 0])->assertSessionHasNoErrors();
        $this->assertSame(0, $keeping->activityDays());
    }
}
