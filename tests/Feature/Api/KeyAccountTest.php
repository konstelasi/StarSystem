<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

/**
 * The account a key acts as is not a person's, so nothing meant for people
 * reaches it.
 */
class KeyAccountTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase;

    private User $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
        $this->account = $this->keys()->create(User::factory()->create(), 'Booking form', [], [])['key']->account;
        $this->account->forceFill(['password' => Hash::make('password'), 'email_verified_at' => now()])->save();
    }

    public function test_it_cannot_sign_in_even_with_the_right_password()
    {
        $this->post(route('login.store'), ['email' => $this->account->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->assertFalse(Auth::attempt(['email' => $this->account->email, 'password' => 'password']));
        $this->assertNull(Auth::getProvider()->retrieveById($this->account->id));
    }

    public function test_it_gets_no_password_reset_link()
    {
        Mail::fake();

        $this->assertSame(Password::INVALID_USER, Password::sendResetLink(['email' => $this->account->email]));
    }

    public function test_a_session_as_that_account_reaches_nothing()
    {
        $this->actingAs($this->account)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->actingAs($this->account)->getJson(route('admin.api.files.index'))->assertForbidden();
    }

    public function test_its_permissions_cannot_be_given_to_a_person_as_a_role()
    {
        $admin = User::factory()->create();
        $role = Role::query()->where('is_api_key', true)->sole();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        $this->post(route('admin.users.invites.store'), ['email' => 'sam@example.com', 'role_id' => $role->id])->assertSessionHasErrors('role_id');
        $this->get(route('admin.roles.edit', $role->id))->assertNotFound();
        $this->delete(route('admin.roles.destroy', $role->id))->assertNotFound();
    }

    public function test_the_install_owner_does_not_find_it_among_the_accounts()
    {
        $this->actingAs(User::factory()->installOwner()->create())->withSession(['auth.password_confirmed_at' => time()]);

        $this->withoutVite()->get(route('admin.accounts', ['q' => 'Booking']))
            ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 0));
        $this->post(route('admin.accounts.reset-link', $this->account))->assertForbidden();
    }
}
