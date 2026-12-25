<?php

namespace Tests\Feature\Admin;

use App\Activity\ActivityAction;
use App\Mail\TwoFactorRemoved;
use App\Models\Activity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AccountControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.default' => 'log']);
        $this->owner = User::factory()->installOwner()->create();
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_no_site_role_reaches_accounts(): void
    {
        $member = User::factory()->withTwoFactor()->create();
        $this->actingAs(User::factory()->create());

        $this->get(route('admin.accounts'))->assertForbidden();
        $this->post(route('admin.accounts.reset-link', $member))->assertForbidden();
        $this->delete(route('admin.accounts.two-factor', $member), ['current_password' => 'password'])->assertForbidden();
        $this->assertNotNull($member->refresh()->two_factor_secret);
    }

    public function test_the_owner_is_shown_a_reset_link_once_where_mail_does_not_work(): void
    {
        $member = User::factory()->create();

        $response = $this->from(route('admin.accounts'))->followingRedirects()
            ->post(route('admin.accounts.reset-link', $member));

        $link = $response->viewData('page')['flash']['reset']['link'];
        $this->assertTrue(Password::broker()->tokenExists($member, basename((string) parse_url($link, PHP_URL_PATH))));
        $this->assertSame(ActivityAction::INSTALL_RESET_LINK, Activity::withoutGlobalScopes()->whereNull('tenant_id')->sole()->action);
    }

    public function test_turning_two_factor_off_needs_the_owners_password_and_changes_nothing_else(): void
    {
        $member = User::factory()->withTwoFactor()->create();
        $password = $member->password;

        $this->delete(route('admin.accounts.two-factor', $member), ['current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');
        $this->assertNotNull($member->refresh()->two_factor_secret);

        DB::table('password_reset_tokens')->insert(['email' => $member->email, 'token' => 'x', 'created_at' => now()]);
        config(['mail.default' => 'smtp']);
        Mail::fake();

        $this->delete(route('admin.accounts.two-factor', $member), ['current_password' => 'password'])
            ->assertSessionHasNoErrors();

        $member->refresh();
        $this->assertNull($member->two_factor_secret);
        $this->assertNull($member->two_factor_recovery_codes);
        $this->assertNotNull($member->two_factor_removed_at);
        $this->assertSame($password, $member->password);
        $this->assertSame(1, $member->session_epoch);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        Mail::assertSent(TwoFactorRemoved::class, fn (TwoFactorRemoved $mail) => $mail->hasTo($member->email));
        $this->assertSame(ActivityAction::INSTALL_TWO_FACTOR_REMOVED, Activity::withoutGlobalScopes()->whereNull('tenant_id')->sole()->action);
    }

    public function test_the_owners_own_account_is_not_covered(): void
    {
        $this->post(route('admin.accounts.reset-link', $this->owner))->assertForbidden();
        $this->delete(route('admin.accounts.two-factor', $this->owner), ['current_password' => 'password'])->assertForbidden();
    }

    public function test_the_person_can_close_the_notice(): void
    {
        $member = User::factory()->create();
        $member->forceFill(['two_factor_removed_at' => now()])->save();

        $this->actingAs($member)->delete(route('two-factor.notice.dismiss'))->assertRedirect();

        $this->assertNull($member->refresh()->two_factor_removed_at);
    }
}
