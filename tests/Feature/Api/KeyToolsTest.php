<?php

namespace Tests\Feature\Api;

use App\Access\Ability;
use App\AiApps\Tools\KeyTools;
use App\AiApps\Tools\ModuleTools;
use App\Hooks\HookRegistry;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\ApiKeyTool;
use App\Models\Module;
use App\Models\User;
use App\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Concerns\CrossSite;
use Tests\Concerns\InteractsWithModules;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

/**
 * The tools of a module a key holds. What an app can do with them is tested
 * with the other tools.
 */
class KeyToolsTest extends TestCase
{
    use CrossSite, InteractsWithModules, MakesApiKeys, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
        $this->useTemporaryModulesFolder();
        $this->addFixtureModule('Shop');
        app(ModuleManager::class)->enable('shop');
        $this->reload();
    }

    /** Loads the modules the way the next request would. */
    private function reload(): void
    {
        app(HookRegistry::class)->removeOwnedBy('shop');
        $this->bootModules();
    }

    /**
     * @return array<string, string> What a form sends for these tools.
     */
    private function tick(string ...$short): array
    {
        $tools = app(ModuleTools::class)->all();

        return array_combine(
            array_map(fn (string $name) => "shop-{$name}", $short),
            array_map(fn (string $name) => $tools["shop-{$name}"]->mark(), $short),
        );
    }

    private function seller(): User
    {
        return $this->person(['shop.see_stock', 'shop.change_stock']);
    }

    /** @param  array<string, string>  $tools */
    private function keyWith(User $maker, array $tools, string $name = 'Stock app'): ApiKey
    {
        return $this->keys()->create($maker, $name, [], [], null, $tools)['key'];
    }

    /** @return list<string> */
    private function held(ApiKey $key): array
    {
        return ApiKeyTool::query()->where('key_id', $key->id)->orderBy('tool')->pluck('tool')->all();
    }

    public function test_a_key_holds_the_tools_it_was_given_and_the_log_says_so()
    {
        $maker = $this->seller();
        $key = $this->keyWith($maker, $this->tick('look_up_stock'));

        $this->assertSame(['shop-look_up_stock'], $this->held($key));
        $this->assertSame(['Look up stock (Shop)'], Activity::query()->where('action', 'api_key.created')->sole()->properties['tools_added']);

        // Saving without a word about tools leaves them.
        $this->keys()->update($key, $maker, 'Stock app', [], []);
        $this->assertSame(['shop-look_up_stock'], $this->held($key));

        $this->keys()->update($key, $maker, 'Stock app', [], [], null, $this->tick('set_stock'));
        $this->assertSame(['shop-set_stock'], $this->held($key));

        $said = Activity::query()->where('action', 'api_key.updated')->sole()->properties;
        $this->assertSame([['Set the stock (Shop)'], ['Look up stock (Shop)']], [$said['tools_added'], $said['tools_removed']]);
    }

    public function test_nobody_gives_a_tool_they_could_not_read_or_do_not_hold()
    {
        $onlySees = $this->person(['shop.see_stock']);
        $asked = $this->tick('look_up_stock');

        $this->assertFalse($this->keys()->exceeds($onlySees, [], [], $asked));
        $this->assertTrue($this->keys()->exceeds($onlySees, [], [], $this->tick('set_stock')));
        $this->assertTrue($this->keys()->exceeds($onlySees, [], [], ['shop-look_up_stock' => str_repeat('0', 64)]));
        $this->assertTrue($this->keys()->exceeds($onlySees, [], [], ['shop-nothing' => str_repeat('0', 64)]));
        $this->assertTrue($this->keys()->exceeds($this->person([Ability::KEYS_CREATE]), [], [], $asked));
    }

    public function test_changing_a_key_needs_the_abilities_of_its_tools_also_while_the_module_is_off()
    {
        $maker = $this->seller();
        $onlySees = $this->person(['shop.see_stock']);
        $key = $this->keyWith($maker, $this->tick('set_stock'));

        $this->assertTrue($this->keys()->mayChange($maker, $key));
        $this->assertFalse($this->keys()->mayChange($onlySees, $key));

        app(ModuleManager::class)->disable('shop');
        $this->reload();

        $this->assertSame([], app(ModuleTools::class)->all());
        $this->assertTrue($this->keys()->mayChange($maker, $key));
        $this->assertFalse($this->keys()->mayChange($onlySees, $key));

        // No form can show the tool now, so saving keeps the tick.
        $this->keys()->update($key, $maker, 'Stock app', [], [], null, []);
        $this->assertSame(['shop-set_stock'], $this->held($key));
    }

    public function test_removing_a_module_takes_its_tools_from_every_key_of_every_site()
    {
        $maker = $this->seller();
        $here = $this->keyWith($maker, $this->tick('look_up_stock'));

        $this->asSite($this->makeSite('second.example'));
        $this->keyWith($this->seller(), $this->tick('set_stock'), 'Other app');
        $this->asSite($this->defaultSite());

        // Off keeps them, and so does an update that leaves them alone.
        app(ModuleManager::class)->disable('shop');
        $this->reload();
        $this->assertSame(2, DB::table('ss_api_key_tools')->count());

        app(ModuleManager::class)->uninstall('shop', deleteData: false);
        $this->assertSame(0, DB::table('ss_api_key_tools')->count());

        $this->addFixtureModule('Shop');
        app(ModuleManager::class)->enable('shop');
        $this->reload();
        $this->assertSame([], $this->held($here));
    }

    public function test_removing_the_record_of_a_module_whose_folder_is_gone_does_the_same()
    {
        $this->keyWith($this->seller(), $this->tick('look_up_stock'));
        File::deleteDirectory($this->modulesPath.'/Shop');

        // What no module is called takes nothing with it.
        app(ModuleManager::class)->uninstall('%', deleteData: false);
        $this->assertSame(1, DB::table('ss_api_key_tools')->count());

        app(ModuleManager::class)->uninstall('shop', deleteData: false);
        $this->assertSame([0, 0], [DB::table('ss_api_key_tools')->count(), Module::query()->count()]);
    }

    public function test_a_revoked_key_is_still_described_by_what_it_was_given()
    {
        $posts = $this->model('posts');
        $key = $this->keys()->create($this->seller(), 'Stock app', [], [$posts->id => [Ability::ENTRIES_PUBLISH]], null, $this->tick('set_price'))['key'];

        $this->keys()->revoke($key, $this->seller());

        $this->assertSame(['Use "Set the price" from Shop'], app(KeyTools::class)->sentences($key->refresh()));
    }

    public function test_a_module_that_adds_a_tool_its_manifest_does_not_list_is_switched_off()
    {
        $file = $this->modulesPath.'/Shop/module.json';
        $manifest = json_decode((string) file_get_contents($file), true);
        unset($manifest['tools']['probe']);
        file_put_contents($file, json_encode($manifest));

        $this->reload();

        $module = Module::query()->where('slug', 'shop')->sole();
        $this->assertFalse($module->enabled);
        $this->assertStringContainsString("Shop adds the tool shop.probe, which its module.json doesn't list", (string) $module->last_error);
        $this->assertSame([], app(ModuleTools::class)->all());
    }
}
