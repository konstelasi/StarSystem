<?php

namespace Tests\Feature\Admin;

use App\Access\Ability;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

/**
 * Keys outlive the access of whoever made them, so the pages that pause or
 * remove a person say which ones they know.
 */
class UserKeysTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->asSite($this->defaultSite());
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_the_users_pages_name_the_keys_somebody_knows()
    {
        $admin = User::factory()->create();
        $sam = User::factory()->create(['name' => 'Sam']);
        $key = $this->keys()->create($sam, 'Newsletter', [Ability::MEDIA_VIEW], [])['key'];
        $member = SiteUser::query()->where('user_id', $sam->id)->sole();

        $this->actingAs($admin)->get(route('admin.users.show', $member))->assertInertia(fn (Assert $page) => $page
            ->where('member.keys', ['count' => 1, 'list' => [['id' => $key->id, 'name' => 'Newsletter']]]));

        // Told how many, and not which, without the ability to see keys.
        $this->actingAs($this->person([Ability::USERS_VIEW]))->get(route('admin.users.index', ['q' => $sam->email]))->assertInertia(fn (Assert $page) => $page
            ->where('members.0.keys', ['count' => 1, 'list' => []]));

        $this->actingAs($admin)->delete(route('admin.users.destroy', $member));
        $this->get(route('admin.keys.index'))->assertInertia(fn (Assert $page) => $page
            ->where('keys.0.status', 'active')
            ->where('keys.0.maker', 'Sam')
            ->where('keys.0.makerLeft', true));
    }
}
