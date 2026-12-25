<?php

namespace Tests\Feature;

use App\Access\Ability;
use App\Models\Role;
use App\Models\Site;
use App\Models\SiteUser;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    public function test_each_next_step_goes_away_once_it_is_done(): void
    {
        $this->asSite($this->defaultSite());
        $admin = $this->administrator();

        $this->assertSteps($admin, ['model', 'invite']);

        $model = $this->model('pages');
        $this->assertSteps($admin, ['public', 'invite']);

        app(PublicAccess::class)->put(new PublicModel($model->id, null));
        $this->assertSteps($admin, []);

        app(PublicAccess::class)->forget($model->id);
        $this->keys()->create($admin, 'App', [], []);
        $this->assertSteps($admin, []);
    }

    public function test_a_second_member_ends_the_invite_step(): void
    {
        $this->asSite($this->defaultSite());
        $admin = $this->administrator();

        User::factory()->create();

        $this->assertSteps($admin, ['model']);
    }

    public function test_someone_who_can_do_none_of_it_is_given_no_steps(): void
    {
        $this->asSite($this->defaultSite());
        $editor = $this->person([Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE]);

        $this->assertSteps($editor, []);
    }

    public function test_another_sites_models_count_for_nothing(): void
    {
        $other = Site::create(['name' => 'Other', 'domains' => ['other.example']]);
        $this->asSite($other);
        $this->model('pages');

        $this->asSite($this->defaultSite());

        $this->assertSteps($this->administrator(), ['model', 'invite']);
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn(Role::ADMINISTRATOR)->id]);

        return $user;
    }

    /**
     * @param  list<string>  $keys
     */
    private function assertSteps(User $user, array $keys): void
    {
        $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->has('hookSlots')
            ->where('steps', fn ($steps) => collect($steps)->pluck('key')->all() === $keys));
    }
}
