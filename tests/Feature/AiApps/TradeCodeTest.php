<?php

namespace Tests\Feature\AiApps;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Activity\ActivityDescriber;
use App\AiApps\AiAppsSwitch;
use App\AiApps\ConnectedApps;
use App\AiApps\SignIn\Choice;
use App\AiApps\SignIn\ClientDocument;
use App\AiApps\SignIn\ConnectCodes;
use App\AiApps\SignIn\ConnectRequest;
use App\AiApps\SiteAddress;
use App\Api\ApiKeyRejected;
use App\Models\Activity;
use App\Models\AiAppCode;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

/**
 * An app trades the code from the browser for a key's secret.
 */
class TradeCodeTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase;

    private const APP = 'https://claude.ai/oauth/client';

    private const BACK = 'https://claude.ai/api/mcp/auth_callback';

    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    private SchemaModel $posts;

    private User $rina;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
        app(AiAppsSwitch::class)->set(true);

        $this->posts = $this->model('posts');
        $this->rina = $this->person([Ability::KEYS_CREATE, Ability::KEYS_UPDATE, Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE]);
    }

    private function code(?int $renews = null, string $name = 'Claude'): string
    {
        $site = SiteAddress::of(Request::create('https://bakery.example/admin/connect'));

        $request = ConnectRequest::read([
            'redirect_uri' => self::BACK, 'response_type' => 'code', 'code_challenge_method' => 'S256',
            // The pair from the standard that defines the challenge.
            'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
        ], new ClientDocument(self::APP, 'Claude', [self::BACK]), $site);

        return app(ConnectCodes::class)->issue($this->rina, $request, new Choice(
            $name, [], [$this->posts->id => [Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE]], CarbonImmutable::now()->addDays(90), $renews,
        ));
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function trade(string $code, array $change = [], string $origin = 'https://bakery.example'): TestResponse
    {
        return $this->post("{$origin}/api/mcp/token", array_filter([
            'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => self::APP, 'redirect_uri' => self::BACK,
            'code_verifier' => self::VERIFIER, 'resource' => 'https://bakery.example/api/mcp', ...$change,
        ], fn ($value) => $value !== null));
    }

    public function test_a_code_becomes_an_ordinary_key_once()
    {
        $code = $this->code();
        $this->assertSame(0, ApiKey::query()->count(), 'Nothing is made before the trade.');
        $this->assertDatabaseMissing('ss_ai_app_codes', ['code_hash' => $code]);

        $answer = $this->trade($code)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(['access_token', 'token_type', 'expires_in', 'scope'], array_keys($answer->json()));
        $this->assertSame(['Bearer', 'content'], [$answer->json('token_type'), $answer->json('scope')]);
        $this->assertEqualsWithDelta(90 * 86400, $answer->json('expires_in'), 60);

        $key = $this->keys()->authenticate($answer->json('access_token'), '10.0.0.1');
        $this->assertSame(['Claude', self::APP, $this->rina->id], [$key->name, $key->ai_app_id, $key->created_by]);
        $this->assertSame([$this->posts->id => [Ability::ENTRIES_CREATE, Ability::ENTRIES_VIEW]], $key->role->modelAbilities());

        $row = Activity::query()->where('action', ActivityAction::AI_APP_CONNECTED)->sole();
        $this->assertSame($this->rina->id, $row->actor_id);
        $this->assertSame(['from claude.ai'], ActivityDescriber::details($row));

        // The code turning up again means somebody else saw it.
        $this->trade($code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->expectException(ApiKeyRejected::class);
        $this->keys()->authenticate($answer->json('access_token'), '10.0.0.1');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function wrong(): array
    {
        return [
            'another app' => [['client_id' => 'https://evil.example/client'], 'invalid_grant'],
            'another address to go back to' => [['redirect_uri' => 'https://claude.ai/other'], 'invalid_grant'],
            'another verifier' => [['code_verifier' => str_repeat('a', 43)], 'invalid_grant'],
            'another code' => [['code' => str_repeat('a', 48)], 'invalid_grant'],
            'no verifier' => [['code_verifier' => null], 'invalid_request'],
            'no code' => [['code' => null], 'invalid_request'],
            'a code in a list' => [['code' => ['a']], 'invalid_request'],
            'no kind of trade' => [['grant_type' => null], 'invalid_request'],
            'a renewal' => [['grant_type' => 'refresh_token'], 'unsupported_grant_type'],
            'no app' => [['client_id' => 'claude'], 'invalid_client'],
            'another site' => [['resource' => 'https://other.example/api/mcp'], 'invalid_target'],
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('wrong')]
    public function test_a_wrong_trade_makes_no_key_and_leaves_the_code(array $change, string $error)
    {
        $code = $this->code();

        $this->trade($code, $change)->assertStatus(400)->assertJson(['error' => $error])->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(0, ApiKey::query()->count());

        // Without the resource, since older apps don't send one.
        $this->trade($code, ['resource' => null])->assertOk();
    }

    public function test_a_code_ends_after_two_minutes_and_works_on_its_own_domain_only()
    {
        $code = $this->code();
        $this->trade($code, ['resource' => null], 'https://www.bakery.example')->assertJson(['error' => 'invalid_grant']);
        $this->trade($code, origin: 'http://bakery.example')->assertForbidden();

        $this->travel(121)->seconds();
        $this->trade($code)->assertJson(['error' => 'invalid_grant']);
        $this->assertSame(0, ApiKey::query()->count());

        app(ConnectCodes::class)->prune();
        $this->assertSame(1, AiAppCode::query()->count());
        $this->travel(2)->days();
        app(ConnectCodes::class)->prune();
        $this->assertSame(0, AiAppCode::query()->count());
    }

    public function test_a_permission_lost_meanwhile_stops_the_trade()
    {
        $code = $this->code();
        $weaker = Role::create(['tenant_id' => $this->defaultSite()->id, 'name' => 'Weaker']);
        $weaker->syncAbilities([Ability::KEYS_CREATE, Ability::ENTRIES_VIEW]);
        SiteUser::query()->where('user_id', $this->rina->id)->update(['role_id' => $weaker->id]);
        app(SiteAccess::class)->forget();

        $this->trade($code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertSame(0, ApiKey::query()->count());
    }

    public function test_renewing_keeps_the_key_and_ends_its_old_secret()
    {
        $old = $this->trade($this->code())->json('access_token');
        $key = ApiKey::query()->sole();
        $this->assertTrue(app(ConnectedApps::class)->renewable($this->rina, self::APP)->sole()->is($key));
        $this->assertCount(0, app(ConnectedApps::class)->renewable($this->rina, 'https://chatgpt.com/oauth/client.json'));
        $this->assertCount(0, app(ConnectedApps::class)->renewable($this->person([Ability::KEYS_CREATE, Ability::KEYS_UPDATE]), self::APP));

        $new = $this->trade($this->code($key->id))->assertOk()->json('access_token');

        $this->assertSame(1, ApiKey::query()->count());
        $this->assertTrue($this->keys()->authenticate($new, '10.0.0.1')->is($key));
        $this->assertSame('Claude', $key->refresh()->name);
        $this->assertTrue(Activity::query()->where('action', ActivityAction::AI_APP_RENEWED)->exists());

        try {
            $this->keys()->authenticate($old, '10.0.0.1');
            $this->fail('The old secret still works.');
        } catch (ApiKeyRejected $e) {
            $this->assertSame('key_revoked', $e->reason);
        }

        // A second connection beside it gets a name of its own.
        $this->trade($this->code())->assertOk();
        $this->assertSame(['Claude', 'Claude 2'], ApiKey::query()->orderBy('id')->pluck('name')->all());
    }

    public function test_a_code_of_another_site_is_unknown_and_guessing_is_slowed()
    {
        config(['starsystem.multisite' => true]);
        $code = $this->code();
        $this->asSite($this->makeSite('other.example'));
        app(AiAppsSwitch::class)->set(true);

        for ($n = 0; $n < 30; $n++) {
            $this->trade($code, ['resource' => null], 'https://other.example')->assertStatus(400);
        }

        $this->trade($code, ['resource' => null], 'https://other.example')->assertStatus(429)->assertHeader('Retry-After');
    }
}
