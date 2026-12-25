<?php

namespace Tests\Feature\Admin;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\Models\ApiKey;
use App\Models\ApiKeySecret;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

/**
 * The API keys pages. What a key may do once it exists is tested with the
 * service and the caller.
 */
class ApiKeyControllerTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->asSite($this->defaultSite());
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    private function form(array $with = []): array
    {
        return ['name' => 'Booking form', 'files' => [], 'models' => [], 'expires_on' => null, ...$with];
    }

    public function test_the_secret_is_shown_once_and_the_key_holds_what_was_ticked()
    {
        $posts = $this->model('posts');
        $admin = User::factory()->create();
        $day = now()->addDays(30)->format('Y-m-d');

        $response = $this->actingAs($admin)->post(route('admin.keys.store'), $this->form([
            'files' => [Ability::MEDIA_VIEW],
            // The narrower forms beside the wide ones add nothing.
            'models' => [$posts->id => [Ability::ENTRIES_VIEW, KeyAbility::ENTRIES_VIEW_PUBLISHED, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE_OWN]],
            'expires_on' => $day,
        ]));

        $key = ApiKey::query()->sole();
        $response->assertRedirect(route('admin.keys.show', $key))->assertSessionHasNoErrors();
        $this->assertSame("{$day} 23:59:59", $key->expires_at->format('Y-m-d H:i:s'));
        $this->assertEqualsCanonicalizing([Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE_OWN], $key->role->modelAbilities()[$posts->id]);

        // While it waits for the next page it is not readable in the session.
        $this->assertStringNotContainsString('ssk_', json_encode(session()->all()));

        $page = $this->get(route('admin.keys.show', $key))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/keys/Show')
                ->where('permissions.0.may', ['See all Posts, drafts too', 'Create Posts', 'Edit Posts it created'])
                ->where('files', ['See files'])
                ->where('changeable', true)
                ->where('apiUrl', url('/api/v1'))
                ->hasFlash('secret'));
        $token = $page->viewData('page')['flash']['secret'];
        $this->assertStringNotContainsString($token, json_encode($page->viewData('page')['props']));
        $this->get(route('admin.keys.index'))->assertInertia(fn (Assert $page) => $page->where('apiUrl', url('/api/v1')));
        $this->assertSame($key->id, $this->keys()->authenticate($token, '10.0.0.1')->id);

        $this->get(route('admin.keys.show', $key))->assertInertia(fn (Assert $page) => $page->missingFlash('secret'));
    }

    public function test_a_key_that_makes_no_sense_or_reaches_too_far_is_refused()
    {
        $posts = $this->model('posts');
        $pages = $this->model('pages');
        $admin = User::factory()->create();
        $this->actingAs($admin);
        $store = fn (array $with) => $this->post(route('admin.keys.store'), $this->form($with));
        $read = [$posts->id => [Ability::ENTRIES_VIEW]];

        $store([])->assertSessionHasErrors('models');
        $store(['models' => [$posts->id => [Ability::ENTRIES_PUBLISH]]])->assertSessionHasErrors('models');
        $store(['models' => [999999 => [Ability::ENTRIES_VIEW]]])->assertSessionHasErrors('models');
        $store(['models' => [$posts->id => [Ability::MODELS_DELETE]]])->assertSessionHasErrors("models.{$posts->id}.0");
        $store(['files' => [Ability::USERS_VIEW]])->assertSessionHasErrors('files.0');
        $store(['models' => $read, 'expires_on' => now()->subDay()->format('Y-m-d')])->assertSessionHasErrors('expires_on');
        $this->assertSame(0, ApiKey::query()->count());

        $writer = $this->person([Ability::KEYS_VIEW, Ability::KEYS_CREATE], [$posts->id => [Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE]]);
        $this->actingAs($writer);
        $store(['models' => [$pages->id => [Ability::ENTRIES_VIEW]]])->assertSessionHasErrors('models');
        $store(['models' => [$posts->id => [Ability::ENTRIES_CREATE, Ability::ENTRIES_PUBLISH]]])->assertSessionHasErrors('models');
        $store(['models' => $read])->assertSessionHasNoErrors();

        // The name is taken until the key is revoked.
        $store(['models' => $read])->assertSessionHasErrors('name');
        $this->keys()->revoke(ApiKey::query()->sole(), $admin);
        $store(['models' => $read])->assertSessionHasNoErrors();
    }

    public function test_changing_and_rotating_need_all_the_key_holds_and_revoking_does_not()
    {
        $posts = $this->model('posts');
        $admin = User::factory()->create();
        $key = $this->keys()->create($admin, 'Site builder', [], [$posts->id => [Ability::ENTRIES_VIEW, Ability::ENTRIES_DELETE]])['key'];
        $helper = $this->person([Ability::KEYS_VIEW, Ability::KEYS_UPDATE, Ability::KEYS_REVOKE, Ability::ENTRIES_VIEW]);
        $narrower = $this->form(['models' => [$posts->id => [Ability::ENTRIES_VIEW]]]);

        $this->actingAs($helper);
        $this->get(route('admin.keys.show', $key))->assertInertia(fn (Assert $page) => $page->where('changeable', false));
        $this->get(route('admin.keys.edit', $key))->assertForbidden();
        $this->put(route('admin.keys.update', $key), $narrower)->assertForbidden();
        $this->post(route('admin.keys.rotate', $key), ['overlap' => 0])->assertForbidden();

        $this->actingAs($admin);
        $this->put(route('admin.keys.update', $key), $narrower)->assertRedirect(route('admin.keys.show', $key));
        $this->assertSame('Booking form', $key->refresh()->name);
        $this->post(route('admin.keys.rotate', $key), ['overlap' => 5])->assertSessionHasErrors('overlap');
        $this->post(route('admin.keys.rotate', $key), ['overlap' => 60])->assertSessionHasNoErrors();
        $this->assertSame(2, ApiKeySecret::query()->count());

        $this->actingAs($helper)->delete(route('admin.keys.revoke', $key))->assertRedirect(route('admin.keys.index'));
        $this->assertTrue($key->refresh()->isRevoked());
        $this->actingAs($admin)->put(route('admin.keys.update', $key), $narrower)->assertForbidden();
    }

    public function test_each_action_asks_for_its_own_ability_and_a_password()
    {
        $key = $this->keys()->create(User::factory()->create(), 'One', [Ability::MEDIA_VIEW], [])['key'];

        $this->actingAs($this->person([Ability::KEYS_VIEW, Ability::MEDIA_VIEW]));
        $this->get(route('admin.keys.index'))->assertOk();
        $this->get(route('admin.keys.create'))->assertForbidden();
        $this->post(route('admin.keys.store'), $this->form(['files' => [Ability::MEDIA_VIEW]]))->assertForbidden();
        $this->post(route('admin.keys.rotate', $key), ['overlap' => 0])->assertForbidden();
        $this->delete(route('admin.keys.revoke', $key))->assertForbidden();

        $this->actingAs($this->person([Ability::MEDIA_VIEW]))->get(route('admin.keys.index'))->assertForbidden();

        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => 0])
            ->post(route('admin.keys.store'), $this->form(['files' => [Ability::MEDIA_VIEW]]))
            ->assertRedirect(route('password.confirm'));
    }

    public function test_another_sites_key_is_not_found()
    {
        $key = $this->keys()->create(User::factory()->create(), 'One', [Ability::MEDIA_VIEW], [])['key'];
        DB::table('ss_api_keys')->where('id', $key->id)->update(['tenant_id' => $this->makeSite('other.test')->id]);

        $this->actingAs(User::factory()->create())->get(route('admin.keys.show', $key))->assertNotFound();
        $this->delete(route('admin.keys.revoke', $key))->assertNotFound();
    }
}
