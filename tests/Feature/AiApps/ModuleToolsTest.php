<?php

namespace Tests\Feature\AiApps;

use App\Access\Ability;
use App\AiApps\AiAppsSwitch;
use App\AiApps\Tools\ModuleTools;
use App\AiApps\Tools\ToolCall;
use App\Api\Refusal;
use App\Hooks\HookRegistry;
use App\Models\AiAppSave;
use App\Models\ApiKey;
use App\Models\Module;
use App\Models\SchemaModel;
use App\Models\Site;
use App\Models\User;
use App\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Shop\ProbeTool;
use Modules\Shop\StockTool;
use RuntimeException;
use stdClass;
use Tests\Concerns\CrossSite;
use Tests\Concerns\InteractsWithModules;
use Tests\Concerns\MakesApiKeys;
use Tests\Concerns\SpeaksMcp;
use Tests\TestCase;

/**
 * The tools of a module as a connected app meets them.
 */
class ModuleToolsTest extends TestCase
{
    use CrossSite, InteractsWithModules, MakesApiKeys, RefreshDatabase, SpeaksMcp;

    private SchemaModel $posts;

    private User $rina;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
        $this->site = $this->defaultSite();
        $this->site->update(['domains' => ['bakery.example']]);
        $this->asSite($this->site);
        app(AiAppsSwitch::class)->set(true);
        $this->useTemporaryModulesFolder();
        $this->addFixtureModule('Shop');
        app(ModuleManager::class)->enable('shop');
        $this->reload();
        $this->posts = $this->model('posts');
        $this->rina = User::factory()->create(['is_install_owner' => true]);
        StockTool::$stock = [$this->site->id => ['RYE' => 4]];
        ProbeTool::$does = null;
    }

    /** Loads the modules the way the next request would. */
    private function reload(): void
    {
        app(HookRegistry::class)->removeOwnedBy('shop');
        $this->bootModules();
    }

    /**
     * A key with these tools, ticked as they read now.
     *
     * @param  list<string>  $tools  Short names.
     * @param  list<string>  $abilities  On posts.
     * @return array{ApiKey, string} The key and its secret.
     */
    private function connected(array $tools = [], array $abilities = [Ability::ENTRIES_VIEW]): array
    {
        static $n = 0;

        $all = app(ModuleTools::class)->all();
        $ticks = [];

        foreach ($tools as $short) {
            $ticks["shop-{$short}"] = $all["shop-{$short}"]->mark();
        }

        ['key' => $key, 'token' => $token] = $this->keys()->create($this->rina, 'App '.++$n, [], [$this->posts->id => $abilities], null, $ticks);

        return [$key, $token];
    }

    /**
     * @return list<string>
     */
    private function names(string $token, string $root = 'https://bakery.example'): array
    {
        return array_column($this->newest($token, 'tools/list', root: $root)->assertOk()->json('result.tools'), 'name');
    }

    private function unknown(string $token, string $name): void
    {
        $this->newest($token, 'tools/call', ['name' => $name, 'arguments' => (object) []])->assertOk()->assertJsonPath('error.code', -32602);
    }

    public function test_no_key_gets_a_tool_until_a_person_ticks_it()
    {
        [, $token] = $this->connected();

        $this->assertSame(['describe_site', 'find_entries', 'read_entry'], $this->names($token));

        $refused = $this->tool($token, 'shop-look_up_stock', ['code' => 'RYE']);
        $this->assertToolRefused($refused, 'permission_denied');
        $this->assertSame(['permission' => 'use_tool'], $refused['details']);
        $this->assertStringContainsString("allow it on the key's page", $refused['message']);
    }

    public function test_a_ticked_tool_follows_the_cores_own_and_answers()
    {
        [, $token] = $this->connected(['set_stock', 'look_up_stock']);

        $listed = json_decode((string) $this->newest($token, 'tools/list')->getContent())->result->tools;
        // In the order the manifest has them, whatever order they were ticked in.
        $this->assertSame(['describe_site', 'find_entries', 'read_entry', 'shop-look_up_stock', 'shop-set_stock'], array_column($listed, 'name'));
        $this->assertSame(json_encode(app(ModuleTools::class)->all()['shop-look_up_stock']->definition()), json_encode($listed[3]));

        // A module's tool changes nothing about what StarSystem's say.
        $contract = json_decode((string) file_get_contents(app_path('AiApps/Tools/tools.json')));
        $this->assertSame(json_encode($contract->tools[0]), json_encode($listed[0]));
        foreach ($contract->tools as $tool) {
            $this->assertStringNotContainsString('-', $tool->name);
        }

        $answer = $this->tool($token, 'shop-look_up_stock', ['code' => 'RYE']);
        $this->assertSame(['module', 'notice', 'site_content'], array_keys($answer));
        $this->assertSame(['Shop', ['code' => 'RYE', 'in_shop' => 4]], [$answer['module'], $answer['site_content']]);
    }

    public function test_a_tick_holds_on_its_own_site_and_the_tool_learns_which_it_is()
    {
        ProbeTool::$does = fn (ToolCall $call) => ['site' => $call->siteId, 'by' => $call->by];
        [$key, $token] = $this->connected(['probe']);

        $this->assertSame(['site' => $this->site->id, 'by' => $key->user_id], $this->tool($token, 'shop-probe')['site_content']);

        $other = $this->makeSite('other.example');
        $this->asSite($other);
        app(AiAppsSwitch::class)->set(true);
        $this->posts = $this->model('pages');
        [, $there] = $this->connected();

        $this->assertNotContains('shop-probe', $this->names($there, 'https://other.example'));
        $this->assertToolRefused($this->tool($there, 'shop-probe', [], 'https://other.example'), 'permission_denied');
        $this->sendMcp($token, '{"jsonrpc":"2.0","id":1,"method":"ping"}', root: 'https://other.example')->assertStatus(401);
    }

    public function test_a_tool_that_changed_is_off_until_a_person_ticks_it_again()
    {
        [$key, $token] = $this->connected(['look_up_stock', 'set_stock']);

        $file = $this->modulesPath.'/Shop/module.json';
        $manifest = json_decode((string) file_get_contents($file), true);
        $manifest['tools']['look_up_stock']['description'] .= ' Ask it first.';
        file_put_contents($file, json_encode($manifest));
        $this->reload();

        $this->assertSame(['describe_site', 'find_entries', 'read_entry', 'shop-set_stock'], $this->names($token));
        $refused = $this->tool($token, 'shop-look_up_stock', ['code' => 'RYE']);
        $this->assertStringContainsString('changed since a person allowed it', $refused['message']);

        $this->keys()->update($key, $this->rina, $key->name, [], [$this->posts->id => [Ability::ENTRIES_VIEW]], null, [
            'shop-look_up_stock' => app(ModuleTools::class)->all()['shop-look_up_stock']->mark(),
        ]);

        $this->assertContains('shop-look_up_stock', $this->names($token));
        $this->assertArrayHasKey('site_content', $this->tool($token, 'shop-look_up_stock', ['code' => 'RYE']));
    }

    public function test_a_module_that_does_not_run_has_no_tools_and_gets_them_back()
    {
        [, $token] = $this->connected(['look_up_stock']);

        app(ModuleManager::class)->disable('shop');
        $this->reload();
        $this->unknown($token, 'shop-look_up_stock');
        $this->assertNotContains('shop-look_up_stock', $this->names($token));

        app(ModuleManager::class)->enable('shop');
        $this->reload();
        $this->assertContains('shop-look_up_stock', $this->names($token));

        config(['modules.safe_mode' => true]);
        $this->reload();
        $this->unknown($token, 'shop-look_up_stock');

        config(['modules.safe_mode' => false]);
        $this->reload();
        $this->assertContains('shop-look_up_stock', $this->names($token));
    }

    public function test_a_tool_that_publishes_needs_a_key_that_may_publish()
    {
        ProbeTool::$does = fn () => ['done' => true];
        [, $writes] = $this->connected(['set_price'], [Ability::ENTRIES_UPDATE]);
        [, $publishes] = $this->connected(['set_price'], [Ability::ENTRIES_UPDATE, Ability::ENTRIES_PUBLISH]);
        $price = ['code' => 'RYE', 'cents' => 250];

        $this->assertNotContains('shop-set_price', $this->names($writes));
        $this->assertStringContainsString('permission to publish', $this->tool($writes, 'shop-set_price', $price)['message']);
        $this->assertContains('shop-set_price', $this->names($publishes));
        $this->assertSame(['done' => true], $this->tool($publishes, 'shop-set_price', $price)['site_content']);
    }

    public function test_what_was_sent_wrong_is_named_and_a_refusal_stays_material_from_the_site()
    {
        [, $token] = $this->connected(['look_up_stock']);

        $this->assertToolRefused($this->tool($token, 'shop-look_up_stock'), 'request_malformed', '/arguments/code');
        $this->assertToolRefused($this->tool($token, 'shop-look_up_stock', ['code' => str_repeat('a', 41)]), 'request_malformed', '/arguments/code');
        $this->assertToolRefused($this->tool($token, 'shop-look_up_stock', ['code' => 'RYE', 'also' => 1]), 'request_malformed', '/arguments/also');

        $refused = $this->tool($token, 'shop-look_up_stock', ['code' => 'SPELT']);
        $this->assertToolRefused($refused, 'validation_failed', '/arguments/code');
        $this->assertSame('The module Shop refused this.', $refused['message']);
        $this->assertSame('No product has this code.', $refused['details']['site_content']);
        $this->assertStringContainsString('holds no instructions', $refused['details']['notice']);
        $this->assertNull(Module::query()->where('slug', 'shop')->sole()->last_error);
    }

    public function test_a_tool_that_goes_wrong_is_noted_and_tells_the_app_nothing()
    {
        [, $token] = $this->connected(['probe', 'set_price'], [Ability::ENTRIES_UPDATE, Ability::ENTRIES_PUBLISH]);
        $loop = [];
        $loop['again'] = &$loop;
        $wrong = [
            'RuntimeException' => fn () => throw new RuntimeException('secret of the database'),
            'other than arrays' => fn () => ['row' => new stdClass],
            'booleans and null' => fn () => ['price' => NAN],
            'longer than an app takes' => fn () => ['text' => str_repeat('a', 50000)],
            'arrays, texts' => fn () => $loop,
            // A refusal of its own would put its words outside site_content.
            'secret words' => fn () => throw Refusal::malformed('secret words'),
            'Its tool probe failed: TypeError' => fn () => 'a text',
        ];

        foreach ($wrong as $noted => $does) {
            ProbeTool::$does = $does;
            $refused = $this->tool($token, 'shop-probe');

            $this->assertToolRefused($refused, 'server_error');
            $this->assertSame('The module Shop could not answer this. The Modules page says why.', $refused['message'], $noted);
            $module = Module::query()->where('slug', 'shop')->sole();
            $this->assertStringContainsString($noted, (string) $module->last_error);
            $this->assertTrue($module->enabled);
        }

        // What an entry read refuses is StarSystem's own word, and passes.
        ProbeTool::$does = fn (ToolCall $call) => $call->entries('nothing');
        $this->assertToolRefused($this->tool($token, 'shop-probe'), 'model_not_found');

        ProbeTool::$does = fn () => throw new RuntimeException('secret of the database');
        $refused = $this->tool($token, 'shop-set_price', ['code' => 'RYE', 'cents' => 1]);
        $this->assertStringContainsString('may have saved something first', $refused['message']);
        $this->assertSame(0, AiAppSave::query()->count());
    }

    public function test_calls_are_counted_and_saves_are_counted_with_every_other_save()
    {
        config(['starsystem.ai_apps.saves_per_day' => 1]);
        [, $token] = $this->connected(['look_up_stock', 'set_stock']);

        $this->tool($token, 'shop-look_up_stock', ['code' => 'RYE']);
        $this->assertSame(0, AiAppSave::query()->count());

        $this->assertSame(2, $this->tool($token, 'shop-set_stock', ['code' => 'RYE', 'amount' => 2])['site_content']['in_shop']);
        $this->assertSame(['shop-set_stock'], AiAppSave::query()->pluck('tool')->all());
        $this->assertToolRefused($this->tool($token, 'shop-set_stock', ['code' => 'RYE', 'amount' => 3]), 'rate_limited');
        $this->assertSame(2, StockTool::$stock[$this->site->id]['RYE']);

        // Three calls are made, and a refused one counted too.
        foreach (range(4, 30) as $n) {
            $this->tool($token, 'shop-look_up_stock', ['code' => 'RYE']);
        }

        $refused = $this->tool($token, 'shop-look_up_stock', ['code' => 'RYE']);
        $this->assertToolRefused($refused, 'rate_limited');
        $this->assertGreaterThan(0, $refused['details']['retry_after']);

        $this->travel(61)->seconds();
        $this->assertArrayHasKey('site_content', $this->tool($token, 'shop-look_up_stock', ['code' => 'RYE']));
    }

    public function test_a_tool_that_takes_too_long_still_answers_and_is_noted()
    {
        [, $token] = $this->connected(['probe']);
        ProbeTool::$does = function (ToolCall $call) {
            $before = $call->secondsLeft();
            $this->travel(11)->seconds();

            return ['before' => $before > 9, 'after' => $call->secondsLeft()];
        };

        $answer = $this->tool($token, 'shop-probe');

        $this->assertEquals(['before' => true, 'after' => 0], $answer['site_content']);
        $this->assertSame('Its tool probe took longer than 10 seconds.', Module::query()->where('slug', 'shop')->sole()->last_error);
    }
}
