<?php

namespace Tests\Feature\Settings;

use App\Activity\ActivityAction;
use App\Models\Activity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_page_is_displayed()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/Security')
                ->where('canManageTwoFactor', true)
                ->where('twoFactorEnabled', false),
            );
    }

    public function test_security_page_requires_password_confirmation_when_enabled()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $user = User::factory()->create();

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);

        $response = $this->actingAs($user)
            ->get(route('security.edit'));

        $response->assertRedirect(route('password.confirm'));
    }

    public function test_security_page_renders_without_two_factor_when_feature_is_disabled()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        config(['fortify.features' => []]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/Security')
                ->where('canManageTwoFactor', false)
                ->missing('twoFactorEnabled')
                ->missing('requiresConfirmation'),
            );
    }

    public function test_password_can_be_updated()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('security.edit'));

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    public function test_changing_the_password_is_logged_without_the_password()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

        $row = Activity::query()->sole();
        $this->assertSame(ActivityAction::PASSWORD_CHANGED, $row->action);
        $this->assertSame($user->id, $row->actor_id);
        $this->assertNull($row->properties);
        $this->assertStringNotContainsString('new-password', json_encode($row->toArray()));
    }

    public function test_changing_the_password_signs_out_the_other_devices()
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create();
        $other = User::factory()->create();
        foreach ([[$user, 'phone'], [$other, 'theirs']] as [$owner, $id]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $owner->id, 'ip_address' => '10.0.0.4', 'user_agent' => '', 'payload' => '', 'last_activity' => now()->getTimestamp()]);
        }

        $this->actingAs($user)->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

        $this->assertNotContains('phone', DB::table('sessions')->where('user_id', $user->id)->pluck('id')->all());
        $this->assertSame(['theirs'], DB::table('sessions')->where('user_id', $other->id)->pluck('id')->all());
    }

    public function test_changing_the_password_keeps_this_browser_signed_in_under_a_new_count()
    {
        $user = User::factory()->create();
        $before = (int) $user->fresh()->session_epoch;

        $this->actingAs($user->fresh())->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors();

        $this->assertSame($before + 1, (int) $user->fresh()->session_epoch);
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_a_refused_password_change_leaves_the_other_devices_signed_in()
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create();
        DB::table('sessions')->insert(['id' => 'phone', 'user_id' => $user->id, 'ip_address' => '10.0.0.4', 'user_agent' => '', 'payload' => '', 'last_activity' => now()->getTimestamp()]);

        $this->actingAs($user)->put(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

        $this->assertContains('phone', DB::table('sessions')->where('user_id', $user->id)->pluck('id')->all());
    }

    public function test_changing_the_password_drops_a_waiting_reset_link()
    {
        $user = User::factory()->create();
        $token = Password::broker()->createToken($user);
        $change = ['password' => 'new-password', 'password_confirmation' => 'new-password'];

        $this->actingAs($user)->put(route('user-password.update'), ['current_password' => 'wrong-password', ...$change]);
        $this->assertTrue(Password::broker()->tokenExists($user, $token));

        $this->actingAs($user)->put(route('user-password.update'), ['current_password' => 'password', ...$change]);
        $this->assertFalse(Password::broker()->tokenExists($user, $token));
    }

    public function test_a_refused_password_change_is_not_logged()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

        $this->assertSame(0, Activity::query()->count());
    }

    public function test_correct_password_must_be_provided_to_update_password()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'wrong-password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasErrors('current_password')
            ->assertRedirect(route('security.edit'));
    }
}
