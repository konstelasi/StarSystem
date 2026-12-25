<?php

namespace Tests\Feature\AiApps;

use App\Access\Ability;
use App\AiApps\AiAppsSwitch;
use App\Models\AiAppCode;
use App\Models\ApiKey;
use App\Models\SchemaModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

/**
 * The page where a person decides whether an app is let in.
 */
class ConnectPageTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase;

    private const APP = 'https://claude.ai/oauth/client';

    private const BACK = 'https://claude.ai/api/mcp/auth_callback';

    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    private const ENDPOINT = 'https://bakery.example/admin/connect';

    private SchemaModel $posts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Http::preventStrayRequests();
        $this->asSite($this->defaultSite());
        app(AiAppsSwitch::class)->set(true);
        $this->posts = $this->model('posts');
        $this->documentOf(self::APP, ['client_name' => 'Claude', 'redirect_uris' => [self::BACK, 'http://localhost/callback']]);
    }

    /**
     * Puts the app's document where one read a moment ago would be.
     *
     * @param  array<string, mixed>  $says
     */
    private function documentOf(string $appId, array $says): void
    {
        Cache::put('ai-app-document:'.hash('sha256', $appId), json_encode(['client_id' => $appId, ...$says]), 7200);
    }

    private function confirmed(User $person): self
    {
        return $this->actingAs($person)->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * @param  list<string>  $abilities
     */
    private function maker(array $abilities = [Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE]): User
    {
        return $this->person([Ability::KEYS_CREATE, Ability::KEYS_UPDATE, ...$abilities]);
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function address(array $change = []): string
    {
        return self::ENDPOINT.'?'.http_build_query(array_filter([
            'client_id' => self::APP, 'redirect_uri' => self::BACK, 'response_type' => 'code', 'state' => 'a b&c',
            'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', 'code_challenge_method' => 'S256',
            'resource' => 'https://bakery.example/api/mcp', 'scope' => 'content', ...$change,
        ], fn ($value) => $value !== null));
    }

    private function open(string $address): string
    {
        return $this->get($address)->assertOk()->viewData('page')['props']['request'];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function choose(string $request, array $change = []): TestResponse
    {
        return $this->post(self::ENDPOINT, [
            'request' => $request, 'name' => 'Claude', 'days' => 90, 'files' => [],
            'models' => [$this->posts->id => [Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE]], ...$change,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function sentBackWith(TestResponse $response): array
    {
        $address = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(self::BACK.'?', $address);
        parse_str((string) parse_url($address, PHP_URL_QUERY), $with);

        return $with;
    }

    public function test_a_person_connects_an_app_and_it_gets_its_secret()
    {
        $this->confirmed($this->maker());

        $request = $this->get($this->address())
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/ai-apps/Connect')
                ->where('app', ['name' => 'Claude', 'host' => 'claude.ai', 'goesTo' => 'claude.ai', 'onThisComputer' => false])
                ->where('keyName', 'Claude')
                ->where('renewable', [])
                ->where('models.0.held', fn ($held) => ! collect($held)->contains(Ability::ENTRIES_DELETE))
                ->where('modelRows', fn ($rows) => collect($rows)->pluck('key')->intersect([Ability::ENTRIES_DELETE, Ability::ENTRIES_RESTORE])->isEmpty()))
            ->viewData('page')['props']['request'];

        $with = $this->sentBackWith($this->choose($request)->assertRedirect());
        $this->assertSame(['code', 'state', 'iss'], array_keys($with));
        $this->assertSame(['a b&c', 'https://bakery.example'], [$with['state'], $with['iss']]);
        $this->assertSame(0, ApiKey::query()->count());

        $this->post('https://bakery.example/api/mcp/token', [
            'grant_type' => 'authorization_code', 'code' => $with['code'], 'client_id' => self::APP,
            'redirect_uri' => self::BACK, 'code_verifier' => self::VERIFIER,
        ])->assertOk();
        $this->assertSame('Claude', ApiKey::query()->sole()->name);

        // The button works once.
        $this->choose($request)->assertStatus(400)->assertInertia(fn (Assert $page) => $page->component('admin/ai-apps/ConnectProblem'));

        // The next time the same app is offered to go on with its key.
        $this->get($this->address())->assertInertia(fn (Assert $page) => $page
            ->where('renewable.0.name', 'Claude')
            ->where('keyName', 'Claude 2'));
    }

    public function test_who_may_not_connect_apps_is_told_whom_to_ask_and_nothing_is_fetched()
    {
        $elsewhere = $this->address(['client_id' => 'https://stranger.example/app']);

        $this->get($elsewhere)->assertRedirect(route('login'));
        $this->assertStringStartsWith(self::ENDPOINT.'?client_id=https%3A%2F%2Fstranger.example%2Fapp&', session('url.intended'));

        $this->confirmed($this->person([Ability::ENTRIES_VIEW]))->get($elsewhere)
            ->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/ai-apps/ConnectProblem')
                ->where('message', fn (string $message) => str_contains($message, 'Ask an administrator')));

        $this->actingAs($this->maker())->withSession(['auth.password_confirmed_at' => 0])->get($elsewhere)->assertRedirect(route('password.confirm'));

        Http::assertNothingSent();
    }

    public function test_nothing_is_there_while_the_switch_is_off_and_nothing_goes_over_http()
    {
        $this->confirmed($this->maker());
        $this->get(str_replace('https:', 'http:', $this->address()))->assertForbidden();

        $request = $this->open($this->address());
        app(AiAppsSwitch::class)->set(false);

        $this->get($this->address())->assertNotFound();
        $this->choose($request)->assertNotFound();
    }

    public function test_the_browser_is_never_sent_to_an_address_the_app_does_not_list()
    {
        $this->confirmed($this->maker());

        foreach (['https://evil.example/', self::BACK.'/', self::BACK.'?x=1', 'http://localhost:9/other', '', null] as $back) {
            $this->get($this->address(['redirect_uri' => $back, 'response_type' => 'token']))
                ->assertStatus(400)
                ->assertHeaderMissing('Location')
                ->assertInertia(fn (Assert $page) => $page->component('admin/ai-apps/ConnectProblem'));
        }

        $this->documentOf('https://secret.example/app', ['redirect_uris' => [self::BACK], 'token_endpoint_auth_method' => 'client_secret_basic']);

        foreach (['https://secret.example/app', 'http://claude.ai/oauth/client', 'claude', null] as $app) {
            $this->get($this->address(['client_id' => $app]))->assertStatus(400)->assertHeaderMissing('Location');
        }
    }

    public function test_a_mistake_after_that_goes_back_to_the_app()
    {
        $this->confirmed($this->maker());

        foreach ([
            'unsupported_response_type' => ['response_type' => 'token'],
            'invalid_request' => ['code_challenge_method' => 'plain'],
            'invalid_target' => ['resource' => 'https://other.example/api/mcp'],
        ] as $error => $change) {
            $with = $this->sentBackWith($this->get($this->address($change))->assertRedirect());
            $this->assertSame([$error, 'a b&c', 'https://bakery.example'], [$with['error'], $with['state'], $with['iss']]);
        }
    }

    public function test_cancelling_tells_the_app_and_makes_nothing()
    {
        $this->confirmed($this->maker());
        $request = $this->open($this->address());

        $with = $this->sentBackWith($this->post(self::ENDPOINT, ['request' => $request, 'cancel' => true]));

        $this->assertSame('access_denied', $with['error']);
        $this->assertSame([0, 0], [AiAppCode::query()->count(), ApiKey::query()->count()]);
        $this->choose($request)->assertStatus(400);
    }

    public function test_a_person_gives_no_more_than_they_hold_and_nothing_no_tool_uses()
    {
        $this->confirmed($this->maker([Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE, Ability::ENTRIES_DELETE]));
        $request = $this->open($this->address());
        $id = $this->posts->id;

        foreach ([
            'models' => ['models' => []],
            "models.{$id}.0" => ['models' => [$id => [Ability::ENTRIES_DELETE]]],
            'days' => ['days' => 3650],
            'name' => ['name' => ''],
            'renews' => ['renews' => 999],
            'files.0' => ['files' => [Ability::USERS_VIEW]],
        ] as $field => $change) {
            $this->choose($request, $change)->assertSessionHasErrors($field)->assertRedirectContains(self::ENDPOINT.'?');
        }

        $this->choose($request, ['models' => [$id => [Ability::ENTRIES_UPDATE]]])->assertSessionHasErrors('models');
        $this->choose($request, ['files' => [Ability::MEDIA_UPLOAD]])->assertSessionHasErrors('models');
        $this->choose($request, ['models' => [999999 => [Ability::ENTRIES_VIEW]]])->assertSessionHasErrors('models');
        $this->assertSame(0, AiAppCode::query()->count());

        // None of it used up the request.
        $this->choose($request)->assertSessionHasNoErrors();
        $this->assertSame(1, AiAppCode::query()->count());
    }

    public function test_the_form_cannot_change_what_was_asked_and_belongs_to_one_session()
    {
        $this->confirmed($this->maker());
        $request = $this->open($this->address());

        $this->choose('made-up')->assertStatus(400);
        $this->sentBackWith($this->choose($request, ['redirect_uri' => 'https://evil.example/', 'client_id' => 'https://evil.example/app']));
        $this->assertSame([self::APP, self::BACK], [AiAppCode::query()->sole()->app_id, AiAppCode::query()->sole()->redirect_uri]);

        $request = $this->open($this->address());
        $this->travel(31)->minutes();
        $this->choose($request)->assertStatus(400);

        $request = $this->open($this->address());
        $this->flushSession();
        $this->confirmed($this->maker())->choose($request)->assertStatus(400);
    }

    public function test_an_app_on_this_computer_is_named_as_one()
    {
        $this->confirmed($this->maker())->get($this->address(['redirect_uri' => 'http://localhost:3118/callback']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('app.onThisComputer', true));
    }
}
