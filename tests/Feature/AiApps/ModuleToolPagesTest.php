<?php

namespace Tests\Feature\AiApps;

use App\Access\Ability;
use App\Activity\ActivityDescriber;
use App\AiApps\AiAppsSwitch;
use App\AiApps\Tools\ModuleTools;
use App\Hooks\HookRegistry;
use App\Models\Activity;
use App\Models\AiAppSave;
use App\Models\ApiKey;
use App\Models\ApiKeyTool;
use App\Models\SchemaModel;
use App\Models\User;
use App\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\InteractsWithModules;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

/**
 * The pages where a person allows a key the tools of a module, and sees them
 * afterwards.
 */
class ModuleToolPagesTest extends TestCase
{
    use CrossSite, InteractsWithModules, MakesApiKeys, RefreshDatabase;

    private const APP = 'https://claude.ai/oauth/client';

    private const BACK = 'https://claude.ai/api/mcp/auth_callback';

    private SchemaModel $posts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Http::preventStrayRequests();
        $this->asSite($this->defaultSite());
        app(AiAppsSwitch::class)->set(true);
        $this->useTemporaryModulesFolder();
        $this->addFixtureModule('Shop');
        app(ModuleManager::class)->enable('shop');
        $this->reload();
        $this->posts = $this->model('posts');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Cache::put('ai-app-document:'.hash('sha256', self::APP), json_encode(['client_id' => self::APP, 'client_name' => 'Claude', 'redirect_uris' => [self::BACK]]), 7200);
    }

    /** Loads the modules the way the next request would. */
    private function reload(): void
    {
        app(HookRegistry::class)->removeOwnedBy('shop');
        $this->bootModules();
    }

    private function mark(string $name): string
    {
        return app(ModuleTools::class)->all()[$name]->mark();
    }

    /**
     * @param  list<string>  $abilities
     */
    private function maker(array $abilities): User
    {
        return $this->person([Ability::KEYS_VIEW, Ability::KEYS_CREATE, Ability::KEYS_UPDATE, ...$abilities]);
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    private function form(array $with = []): array
    {
        return ['name' => 'Stock app', 'files' => [], 'models' => [], 'expires_on' => null, ...$with];
    }

    public function test_the_form_of_a_key_offers_each_tool_and_takes_only_what_the_person_holds()
    {
        $seller = $this->maker(['shop.see_stock']);
        $this->actingAs($seller);

        $this->get(route('admin.keys.create'))->assertInertia(fn (Assert $page) => $page
            ->has('tools', 4)
            ->where('tools.0', [
                'name' => 'shop-look_up_stock', 'mark' => $this->mark('shop-look_up_stock'), 'title' => 'Look up stock',
                'description' => 'Gives how many of one product are in the shop right now. It takes the product code.',
                'module' => 'Shop', 'does' => 'reads', 'held' => true, 'needs' => 'See the stock', 'changed' => false, 'ticked' => false,
            ])
            ->where('tools.1.held', false));

        $store = fn (array $tools) => $this->post(route('admin.keys.store'), $this->form(['tools' => $tools]));

        $store(['shop-set_stock' => $this->mark('shop-set_stock')])->assertSessionHasErrors('tools');
        $store(['shop-look_up_stock' => str_repeat('0', 64)])->assertSessionHasErrors('tools');
        $this->post(route('admin.keys.store'), $this->form())->assertSessionHasErrors('models');
        $this->assertSame(0, ApiKey::query()->count());

        // A tool is permission enough for a key.
        $store(['shop-look_up_stock' => $this->mark('shop-look_up_stock')])->assertSessionHasNoErrors();
        $key = ApiKey::query()->sole();

        $this->get(route('admin.keys.show', $key))->assertInertia(fn (Assert $page) => $page->where('tools', ['Use "Look up stock" from Shop']));
        $this->get(route('admin.keys.edit', $key))->assertInertia(fn (Assert $page) => $page->where('tools.0.ticked', true));

        // A form that says nothing about tools leaves them.
        $this->put(route('admin.keys.update', $key), $this->form(['name' => 'Renamed']))->assertSessionHasNoErrors();
        $this->assertSame(1, ApiKeyTool::query()->count());

        $said = Activity::query()->where('action', 'api_key.created')->sole();
        $this->assertContains('allowed the tools Look up stock (Shop)', ActivityDescriber::details($said));
    }

    public function test_a_person_without_the_modules_permission_can_neither_change_nor_rotate_such_a_key()
    {
        $this->actingAs($this->maker(['shop.change_stock']));
        $this->post(route('admin.keys.store'), $this->form(['tools' => ['shop-set_stock' => $this->mark('shop-set_stock')]]))->assertSessionHasNoErrors();
        $key = ApiKey::query()->sole();

        $this->actingAs($this->maker(['shop.see_stock']));
        $this->get(route('admin.keys.show', $key))->assertInertia(fn (Assert $page) => $page->where('changeable', false));
        $this->get(route('admin.keys.edit', $key))->assertForbidden();
        $this->post(route('admin.keys.rotate', $key), ['overlap' => 0])->assertForbidden();
    }

    public function test_the_pages_say_how_a_tool_stands_and_name_what_was_saved_with_it()
    {
        $admin = User::factory()->create(['is_install_owner' => true]);
        $this->actingAs($admin);
        $this->post(route('admin.keys.store'), $this->form(['tools' => [
            'shop-set_stock' => $this->mark('shop-set_stock'),
            'shop-set_price' => $this->mark('shop-set_price'),
        ]]))->assertSessionHasNoErrors();
        $key = ApiKey::query()->sole();
        AiAppSave::create(['key_id' => $key->id, 'tool' => 'shop-set_stock', 'fingerprint' => str_repeat('a', 64)]);
        $shows = function (array $lines) use ($key) {
            $this->get(route('admin.keys.show', $key))->assertInertia(fn (Assert $page) => $page
                ->where('tools', $lines)
                ->where('saves.0.label', 'Used "Set the stock" from Shop'));
        };

        $shows(['Use "Set the stock" from Shop', 'Use "Set the price" from Shop, once the key may publish']);

        $key->forceFill(['ai_app_id' => self::APP, 'ai_app_name' => 'Claude', 'ai_app_connected_at' => now()])->save();
        $this->get(route('admin.ai-apps.index'))->assertInertia(fn (Assert $page) => $page
            ->where('apps.0.may', ['Use "Set the stock" from Shop', 'Use "Set the price" from Shop, once the key may publish']));

        $file = $this->modulesPath.'/Shop/module.json';
        $manifest = json_decode((string) file_get_contents($file), true);
        $manifest['tools']['set_stock']['title'] = 'Count the stock';
        // A tool under an old name that means something else now.
        $manifest['tools']['set_price'] = [...$manifest['tools']['set_stock'], 'title' => 'Set the price', 'description' => 'Changes the price of one product in the shop.'];
        file_put_contents($file, json_encode($manifest));
        $this->reload();

        $this->get(route('admin.keys.show', $key))->assertInertia(fn (Assert $page) => $page->where('tools', [
            '"Count the stock" from Shop changed and waits to be allowed again',
            '"Set the price" from Shop changed and waits to be allowed again',
        ]));

        app(ModuleManager::class)->disable('shop');
        $this->reload();

        $this->get(route('admin.keys.show', $key))->assertInertia(fn (Assert $page) => $page
            ->where('tools', ['"Set the stock" from Shop, which is turned off', '"Set the price" from Shop, which is turned off'])
            ->where('saves.0.label', 'Used "Set the stock" from Shop'));
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function connect(array $change): TestResponse
    {
        $page = 'https://bakery.example/admin/connect';
        $request = $this->get($page.'?'.http_build_query([
            'client_id' => self::APP, 'redirect_uri' => self::BACK, 'response_type' => 'code', 'code_challenge_method' => 'S256',
            'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
        ]))->assertOk()->viewData('page')['props']['request'];

        return $this->post($page, ['request' => $request, 'name' => 'Claude', 'days' => 90, 'files' => [], 'models' => [], ...$change]);
    }

    private function trade(TestResponse $connected): TestResponse
    {
        parse_str((string) parse_url((string) $connected->headers->get('Location'), PHP_URL_QUERY), $with);

        return $this->post('https://bakery.example/api/mcp/token', [
            'grant_type' => 'authorization_code', 'code' => $with['code'], 'client_id' => self::APP,
            'redirect_uri' => self::BACK, 'code_verifier' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk',
        ]);
    }

    public function test_connecting_an_app_gives_the_ticked_tools_and_renewing_keeps_those_still_ticked()
    {
        $this->actingAs($this->maker(['shop.see_stock', 'shop.change_stock']));
        $this->connect([])->assertSessionHasErrors('models');
        $this->connect(['tools' => ['shop-look_up_stock' => str_repeat('0', 64)]])->assertSessionHasErrors('tools');

        $this->trade($this->connect(['tools' => [
            'shop-look_up_stock' => $this->mark('shop-look_up_stock'),
            'shop-set_stock' => $this->mark('shop-set_stock'),
        ]]))->assertOk();
        $key = ApiKey::query()->sole();
        $this->assertSame(['shop-look_up_stock', 'shop-set_stock'], ApiKeyTool::query()->orderBy('tool')->pluck('tool')->all());

        $this->get('https://bakery.example/admin/connect?'.http_build_query([
            'client_id' => self::APP, 'redirect_uri' => self::BACK, 'response_type' => 'code', 'code_challenge_method' => 'S256',
            'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
        ]))->assertInertia(fn (Assert $page) => $page
            ->where('renewable.0.tools', ['shop-look_up_stock', 'shop-set_stock'])
            ->has('tools', 4));

        $this->trade($this->connect(['renews' => $key->id, 'tools' => ['shop-set_stock' => $this->mark('shop-set_stock')]]))->assertOk();
        $this->assertSame(['shop-set_stock'], ApiKeyTool::query()->pluck('tool')->all());
    }

    public function test_a_module_updated_between_the_button_and_the_trade_makes_no_key()
    {
        $this->actingAs($this->maker(['shop.see_stock']));
        $connected = $this->connect(['tools' => ['shop-look_up_stock' => $this->mark('shop-look_up_stock')]]);

        $file = $this->modulesPath.'/Shop/module.json';
        $manifest = json_decode((string) file_get_contents($file), true);
        $manifest['tools']['look_up_stock']['description'] .= ' Ask it first.';
        file_put_contents($file, json_encode($manifest));
        $this->reload();

        $this->trade($connected)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertSame(0, ApiKey::query()->count());
    }
}
