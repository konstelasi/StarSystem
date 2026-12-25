<?php

namespace Tests\Feature\Admin;

use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Activity\InstallLog;
use App\Models\Site;
use App\Models\User;
use App\Sites\CurrentSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InstallLogPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_install_owner_reads_it(): void
    {
        $this->actingAs(User::factory()->create())->get(route('admin.install-log'))->assertForbidden();
    }

    public function test_it_shows_the_rows_of_the_install_and_none_of_a_site(): void
    {
        $owner = User::factory()->installOwner()->create();
        app(CurrentSite::class)->set(Site::findOrFail(1));
        app(ActivityLog::class)->record(ActivityAction::SITE_UPDATED, actor: $owner);
        app(InstallLog::class)->record(ActivityAction::INSTALL_MAIL_CHANGED, 'mail.example.com', actor: $owner);

        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('admin.install-log'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/InstallLog')
                ->has('rows', 1)
                ->where('rows.0.label', 'Changed the mail settings')
                ->where('rows.0.subject', 'mail.example.com')
                ->where('nextCursor', null));
    }
}
