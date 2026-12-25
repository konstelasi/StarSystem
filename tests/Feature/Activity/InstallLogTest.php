<?php

namespace Tests\Feature\Activity;

use App\Activity\ActivityAction;
use App\Activity\ActivityRow;
use App\Activity\InstallLog;
use App\Models\Activity;
use App\Models\Site;
use App\Models\SiteUser;
use App\Models\User;
use App\Sites\CurrentSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InstallLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_row_of_the_install_belongs_to_no_site(): void
    {
        app(CurrentSite::class)->set(Site::findOrFail(1));
        $owner = User::factory()->installOwner()->create();

        app(InstallLog::class)->record(ActivityAction::INSTALL_UPDATE_FINISHED, null, ['from' => '1.0.0', 'to' => '1.1.0'], $owner);

        // Site pages read through the site scope, so they never see it.
        $this->assertSame(0, Activity::query()->count());

        $row = Activity::withoutGlobalScopes()->sole();
        $this->assertNull($row->tenant_id);
        $this->assertSame($owner->name, $row->actor_name);
        $this->assertSame('An update finished', ActivityRow::from($row)['label']);
        $this->assertSame(['1.0.0 to 1.1.0'], ActivityRow::from($row)['details']);
    }

    public function test_handing_ownership_on_is_written_to_it(): void
    {
        $owner = User::factory()->installOwner()->create();
        $next = User::factory()->create();
        app(CurrentSite::class)->set(Site::findOrFail(1));
        $member = SiteUser::query()->where('user_id', $next->id)->firstOrFail();

        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.users.ownership'), ['member_id' => $member->id, 'email' => $next->email, 'password' => 'password'])
            ->assertRedirect(route('admin.users.index'));

        $row = Activity::withoutGlobalScopes()->whereNull('tenant_id')->sole();
        $this->assertSame(ActivityAction::INSTALL_OWNERSHIP, $row->action);
        $this->assertSame($owner->id, $row->actor_id);
        $this->assertSame($next->email, $row->subject_label);
    }
}
