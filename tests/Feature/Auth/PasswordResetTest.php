<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Security\SignOutEverywhere;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::resetPasswords());
    }

    public function test_reset_password_link_screen_can_be_rendered()
    {
        $response = $this->get(route('password.request'));

        $response->assertOk();
    }

    public function test_reset_password_link_can_be_requested()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_every_address_gets_the_same_answer()
    {
        config(['mail.default' => 'smtp']);
        Notification::fake();

        $user = User::factory()->create();
        $answer = 'If that address has an account, a link to choose a new password is on its way. It works for 60 minutes.';

        foreach ([$user->email, 'nobody@example.com', $user->email] as $email) {
            $this->from(route('password.request'))
                ->post(route('password.email'), ['email' => $email])
                ->assertRedirect(route('password.request'))
                ->assertSessionHasNoErrors()
                ->assertSessionHas('status', $answer);
        }

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_without_mail_every_address_is_told_that_none_can_be_sent()
    {
        config(['mail.default' => 'log']);
        Notification::fake();
        $user = User::factory()->create();
        $answer = "Email isn't set up on this site, so a reset link can't be sent to you.";

        foreach ([$user->email, 'nobody@example.com'] as $email) {
            $this->post(route('password.email'), ['email' => $email])->assertSessionHas('status', $answer);
        }
    }

    public function test_a_mail_that_fails_answers_the_same_and_leaves_no_token()
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $user = User::factory()->create();

        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $user->email])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $user->email)->count());
    }

    public function test_one_address_can_ask_only_five_times_a_minute()
    {
        foreach (range(1, 5) as $try) {
            $this->post(route('password.email'), ['email' => "nobody{$try}@example.com"])->assertRedirect();
        }

        $this->post(route('password.email'), ['email' => 'nobody@example.com'])->assertTooManyRequests();
    }

    public function test_reset_password_screen_can_be_rendered()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
            $response = $this->get(route('password.reset', $notification->token));

            $response->assertOk();

            return true;
        });
    }

    public function test_password_can_be_reset_with_valid_token()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $response = $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);

            $response
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login'));

            return true;
        });
    }

    public function test_resetting_a_password_ends_every_session_the_account_has()
    {
        Notification::fake();
        config(['session.driver' => 'database']);

        $user = User::factory()->create();
        $other = User::factory()->create();
        foreach ([[$user, 'phone'], [$user, 'laptop'], [$other, 'theirs']] as [$owner, $id]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $owner->id, 'ip_address' => '10.0.0.4', 'user_agent' => '', 'payload' => '', 'last_activity' => now()->getTimestamp()]);
        }

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'password',
                'password_confirmation' => 'password',
            ])->assertSessionHasNoErrors();

            return true;
        });

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
    }

    public function test_resetting_a_password_refuses_old_sessions_kept_outside_the_database()
    {
        Notification::fake();
        config(['session.driver' => 'file']);
        $user = User::factory()->create();
        $before = (int) $user->fresh()->session_epoch;

        $this->post(route('password.email'), ['email' => $user->email]);
        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'password',
                'password_confirmation' => 'password',
            ])->assertSessionHasNoErrors();

            return true;
        });

        $this->assertSame($before + 1, (int) $user->fresh()->session_epoch);
        $this->actingAs($user->fresh())
            ->withSession([SignOutEverywhere::SESSION_KEY => $before])
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));
    }

    public function test_the_reset_link_ignores_the_host_the_request_claims(): void
    {
        config(['app.url' => 'https://toko.example/cms']);
        Notification::fake();

        $user = User::factory()->create();

        $this->post('http://attacker.example/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $this->assertStringStartsWith('https://toko.example/cms/reset-password/', $notification->toMail($user)->actionUrl);

            return true;
        });

        // The address was only borrowed for the link.
        $this->assertStringStartsWith('http://attacker.example', url('/'));
    }

    public function test_password_cannot_be_reset_with_invalid_token(): void
    {
        $user = User::factory()->create();

        $response = $this->post(route('password.update'), [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ]);

        $response->assertSessionHasErrors('email');
    }
}
