<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PasswordConfirmationTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirm_password_screen_can_be_rendered()
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('password.confirm'));

        $response->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->component('auth/ConfirmPassword'),
        );
    }

    public function test_guesses_on_the_confirm_page_are_limited()
    {
        $user = User::factory()->create();

        foreach (range(1, 6) as $try) {
            $this->actingAs($user)->post(route('password.confirm.store'), ['password' => 'wrong-password'])->assertRedirect();
        }

        $this->actingAs($user)->post(route('password.confirm.store'), ['password' => 'password'])->assertTooManyRequests();
    }

    public function test_password_confirmation_requires_authentication()
    {
        $response = $this->get(route('password.confirm'));

        $response->assertRedirect(route('login'));
    }
}
