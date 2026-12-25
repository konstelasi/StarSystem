<?php

namespace Tests\Feature\Webhooks;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Models\Activity;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookCall;
use App\Net\UrlGuard;
use App\Sites\CurrentSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

class WebhookPageTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The built manifest doesn't hold a page made after the last build.
        $this->withoutVite();

        $this->asSite($this->defaultSite());
        $this->app->instance(UrlGuard::class, new UrlGuard(fn (string $host) => [$host === 'inner.example' ? '192.168.1.5' : '93.184.216.34']));
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * @param  list<string>  $abilities
     */
    private function person(array $abilities): User
    {
        $role = Role::create(['tenant_id' => 1, 'name' => Str::random(12)]);
        $role->syncAbilities($abilities);
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => $role->id]);
        app(SiteAccess::class)->forget();

        return $user;
    }

    private function admin(): User
    {
        return $this->person([Ability::KEYS_VIEW, Ability::KEYS_CREATE, Ability::KEYS_REVOKE]);
    }

    private function add(string $url = 'https://hooks.example/build/very-private')
    {
        return $this->post(route('admin.webhooks.store'), ['name' => 'Build', 'url' => $url]);
    }

    public function test_the_secret_is_shown_once_and_the_address_never(): void
    {
        $this->actingAs($this->admin());
        $this->add()->assertRedirect(route('admin.webhooks.index'));

        $webhook = Webhook::query()->sole();
        $this->assertStringStartsWith('whsec_', $webhook->secret);
        $this->assertSame(38, strlen($webhook->secret));
        $this->assertSame('hooks.example', $webhook->host);

        $first = $this->get(route('admin.webhooks.index'))->assertOk();
        $this->assertStringContainsString($webhook->secret, $first->getContent());

        $second = $this->get(route('admin.webhooks.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/webhooks/Index')->has('webhooks', 1)->missing('webhooks.0.url')->missing('webhooks.0.secret'));
        $this->assertStringNotContainsString($webhook->secret, $second->getContent());
        $this->assertStringNotContainsString('very-private', $second->getContent());

        $logged = Activity::query()->where('action', 'webhook.added')->sole();
        $this->assertSame(['host' => 'hooks.example'], $logged->properties);
    }

    public function test_an_address_has_to_be_public_https_and_a_site_has_five(): void
    {
        $this->actingAs($this->admin());

        foreach (['https://inner.example/x', 'http://hooks.example/x', 'https://127.0.0.1/', 'not an address'] as $url) {
            $this->add($url)->assertSessionHasErrors('url');
        }

        $this->assertSame(0, Webhook::query()->count());

        foreach (range(1, Webhook::MOST) as $i) {
            $this->add()->assertSessionHasNoErrors();
        }

        $this->add()->assertSessionHasErrors('url');
        $this->assertSame(Webhook::MOST, Webhook::query()->count());
    }

    public function test_each_action_needs_its_ability_and_stays_on_its_site(): void
    {
        $webhook = Webhook::create(['name' => 'Build', 'url' => 'https://hooks.example/x', 'host' => 'hooks.example', 'secret' => 'whsec_test']);

        $this->actingAs($this->person([]))->get(route('admin.webhooks.index'))->assertForbidden();

        $this->actingAs($this->person([Ability::KEYS_VIEW]))->get(route('admin.webhooks.index'))->assertOk();
        $this->add()->assertForbidden();
        $this->post(route('admin.webhooks.test', $webhook->id))->assertForbidden();
        $this->put(route('admin.webhooks.update', $webhook->id), ['active' => false])->assertForbidden();
        $this->delete(route('admin.webhooks.destroy', $webhook->id))->assertForbidden();

        $other = $this->makeSite('other.test');
        app(CurrentSite::class)->set($other);
        $theirs = Webhook::create(['name' => 'Theirs', 'url' => 'https://hooks.example/y', 'host' => 'hooks.example', 'secret' => 'whsec_other']);
        app(CurrentSite::class)->set($this->defaultSite());

        $this->actingAs($this->admin());
        $this->delete(route('admin.webhooks.destroy', $theirs->id))->assertNotFound();
        $this->post(route('admin.webhooks.test', $theirs->id))->assertNotFound();
    }

    public function test_a_test_call_switching_off_and_deleting(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        $this->actingAs($this->admin());
        $this->add();
        $webhook = Webhook::query()->sole();
        $webhook->calls()->create(['changed' => [], 'next_at' => now()->addHour()]);

        $this->post(route('admin.webhooks.test', $webhook->id))->assertRedirect();
        Http::assertSent(fn ($request) => json_decode($request->body(), true)['changes'] === [['model' => null, 'entry' => null, 'change' => 'test', 'public' => false]]);
        $this->assertSame(500, $webhook->refresh()->last_status);
        $this->assertSame(1, WebhookCall::query()->count());

        $this->put(route('admin.webhooks.update', $webhook->id), ['active' => false])->assertRedirect();
        $this->assertFalse($webhook->refresh()->active);
        $this->assertSame(0, WebhookCall::query()->count());

        $this->delete(route('admin.webhooks.destroy', $webhook->id))->assertRedirect();
        $this->assertSame(0, Webhook::query()->count());
    }
}
