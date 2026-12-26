<?php

namespace Tests\Feature\AiApps;

use App\Access\KeyAbility;
use App\AiApps\AiAppsSwitch;
use App\AiApps\Tools\ModuleTools;
use App\AiApps\Tools\ToolCall;
use App\Api\ApiKeys;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use App\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Shop\ProbeTool;
use Tests\Concerns\InteractsWithModules;
use Tests\Concerns\MakesApiContent;
use Tests\Concerns\SpeaksMcp;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * A module's tool reading entries, which takes a real StarDust.
 */
class ModuleToolEntriesTest extends TestCase
{
    use InteractsWithModules, MakesApiContent, RefreshDatabase, SpeaksMcp, UsesStarDust;

    public function test_a_modules_tool_reads_entries_only_as_far_as_the_key_sees_them()
    {
        app(AiAppsSwitch::class)->set(true);
        $this->openBakery();
        $this->useTemporaryModulesFolder();
        $this->addFixtureModule('Shop');
        app(ModuleManager::class)->enable('shop');
        $this->bootModules();

        $this->add($this->posts, ['title' => 'Rye is back', 'published' => 1]);
        $draft = $this->add($this->posts, ['title' => 'Spelt is coming', 'published' => 0]);

        $maker = User::factory()->create();
        SiteUser::query()->where('user_id', $maker->id)->update(['role_id' => Role::builtIn(Role::ADMINISTRATOR)->id]);
        $token = app(ApiKeys::class)->create($maker, 'Shop app', [], [$this->posts->id => [KeyAbility::ENTRIES_VIEW_PUBLISHED]], null, [
            'shop-probe' => app(ModuleTools::class)->all()['shop-probe']->mark(),
        ])['token'];
        $root = "https://{$this->site->domains[0]}";

        ProbeTool::$does = fn (ToolCall $call) => $call->entries('posts');
        $listed = $this->tool($token, 'shop-probe', root: $root)['site_content'];
        $this->assertSame(['Rye is back'], array_map(fn (array $entry) => $entry['fields']['title'], $listed['data']));

        ProbeTool::$does = fn (ToolCall $call) => $call->entry('posts', $draft);
        $this->assertToolRefused($this->tool($token, 'shop-probe', root: $root), 'entry_not_found');
    }
}
