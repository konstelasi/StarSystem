<?php

namespace Tests\Feature\AiApps;

use App\Access\Ability;
use App\Activity\ActivityAction;
use App\AiApps\AiAppsSwitch;
use App\AiApps\ConnectedApps;
use App\AiApps\SignIn\Choice;
use App\Api\ApiKeyRejected;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

/**
 * The admin's page for AI apps.
 */
class AiAppsPageTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase;

    private const PAGE = 'https://bakery.example/admin/ai-apps';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->asSite($this->defaultSite());
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * @return array{key: ApiKey, token: string}
     */
    private function connected(User $person, string $name = 'Claude'): array
    {
        $posts = $this->model(strtolower($name));

        return app(ConnectedApps::class)->connect($person, 'https://claude.ai/oauth/client', 'Claude', new Choice(
            $name, [], [$posts->id => [Ability::ENTRIES_VIEW]], CarbonImmutable::now()->addDays(30),
        ));
    }

    public function test_the_switch_is_off_at_first_and_each_way_needs_its_own_ability()
    {
        $view = $this->person([Ability::KEYS_VIEW]);
        $make = $this->person([Ability::KEYS_VIEW, Ability::KEYS_CREATE]);
        $stop = $this->person([Ability::KEYS_VIEW, Ability::KEYS_REVOKE]);
        $switch = fn (User $person, bool $on) => $this->actingAs($person)->put(self::PAGE, ['on' => $on]);

        $this->actingAs($view)->get(self::PAGE)->assertInertia(fn (Assert $page) => $page
            ->component('admin/ai-apps/Index')
            ->where('on', false)
            ->where('address', 'https://bakery.example/api/mcp')
            ->where('encrypted', true)
            ->where('maySwitchOn', false)
            ->where('maySwitchOff', false)
            ->where('apps', []));

        $switch($view, true)->assertForbidden();
        $switch($stop, true)->assertForbidden();
        $this->assertFalse(app(AiAppsSwitch::class)->isOn());

        $switch($make, true)->assertRedirect();
        $this->assertTrue(app(AiAppsSwitch::class)->isOn());
        $switch($make, true);
        $this->assertSame(1, Activity::query()->where('action', ActivityAction::AI_APPS_SWITCHED_ON)->count());

        $switch($make, false)->assertForbidden();
        $switch($stop, false)->assertRedirect();
        $this->assertFalse(app(AiAppsSwitch::class)->isOn());
        $this->assertTrue(Activity::query()->where('action', ActivityAction::AI_APPS_SWITCHED_OFF)->exists());

        $this->actingAs($this->person([Ability::ENTRIES_VIEW]))->get(self::PAGE)->assertForbidden();
    }

    public function test_connected_apps_are_listed_and_one_can_be_cut_off()
    {
        $admin = User::factory()->create(['name' => 'Rina']);
        ['key' => $claude, 'token' => $token] = $this->connected($admin);
        ['token' => $other] = $this->connected($admin, 'Second');
        $typed = $this->keys()->create($admin, 'Booking form', [Ability::MEDIA_VIEW], [])['key'];

        $this->actingAs($admin)->get(self::PAGE)->assertInertia(fn (Assert $page) => $page
            ->has('apps', 2)
            ->where('apps.0.name', 'Claude')
            ->where('apps.0.host', 'claude.ai')
            ->where('apps.0.person', 'Rina')
            ->where('apps.0.lastUsedAt', null)
            ->where('apps.0.expired', false)
            ->where('apps.0.may', ['See all Claude, drafts too']));

        $this->get(route('admin.keys.show', $claude))->assertInertia(fn (Assert $page) => $page->where('apiKey.connectedFrom', 'claude.ai'));
        $this->get(route('admin.keys.show', $typed))->assertInertia(fn (Assert $page) => $page->where('apiKey.connectedFrom', null));

        $this->delete(self::PAGE."/{$typed->id}")->assertNotFound();
        $this->actingAs($this->person([Ability::KEYS_VIEW, Ability::KEYS_CREATE]))->delete(self::PAGE."/{$claude->id}")->assertForbidden();
        $this->actingAs($admin)->delete(self::PAGE."/{$claude->id}")->assertRedirect();

        $this->assertNotNull($this->keys()->authenticate($other, '10.0.0.1'));
        $this->expectException(ApiKeyRejected::class);
        $this->keys()->authenticate($token, '10.0.0.1');
    }

    public function test_an_app_of_another_site_is_not_there()
    {
        config(['starsystem.multisite' => true]);
        ['key' => $key] = $this->connected(User::factory()->create());

        $this->asSite($this->makeSite('other.example'));
        $this->actingAs(User::factory()->create(['is_install_owner' => true]));

        $this->get('https://other.example/admin/ai-apps')->assertInertia(fn (Assert $page) => $page->where('apps', []));
        $this->delete("https://other.example/admin/ai-apps/{$key->id}")->assertNotFound();
        $this->assertNull(ApiKey::withoutGlobalScopes()->find($key->id)->revoked_at);
    }
}
