<?php

namespace Tests\Feature\AiApps;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\AiApps\AiAppsSwitch;
use App\Entries\ChecksPage;
use App\Entries\PageChecks;
use App\Models\ApiKey;
use App\Models\SchemaModel;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\Concerns\SpeaksMcp;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * The address AI apps send their messages to, with the requests each version
 * of the protocol sends. What the tools do with entries is tested on its own.
 */
class EndpointTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase, SpeaksMcp, WithWebsiteModule;

    private const INITIALIZE = '{"jsonrpc":"2.0","id":0,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{"roots":{"listChanged":true},"sampling":{}},"clientInfo":{"name":"ExampleClient","title":"Example","version":"1.0.0"}}}';

    private const PING = '{"jsonrpc":"2.0","id":1,"method":"ping"}';

    private SchemaModel $posts;

    private User $rina;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
        app(AiAppsSwitch::class)->set(true);
        $this->posts = $this->model('posts');
        $this->rina = User::factory()->create();
    }

    /**
     * @param  list<string>  $abilities
     */
    private function connected(array $abilities = [Ability::ENTRIES_VIEW], array $files = []): string
    {
        static $n = 0;

        return $this->token($this->rina, $files, [$this->posts->id => $abilities], 'App '.++$n);
    }

    /** Every tool is offered only once something checks pages. */
    private function attachCheck(): void
    {
        app(PageChecks::class)->add('core', new class implements ChecksPage
        {
            public function problems(SchemaModel $model, int $entryId): ?array
            {
                return null;
            }
        });
    }

    private function assertRefusal(TestResponse $response, int $status, string $code): TestResponse
    {
        $response->assertStatus($status)->assertJsonPath('jsonrpc', '2.0')->assertJsonPath('id', null)->assertJsonPath('error.code', -32001)->assertJsonPath('error.data.code', $code);
        $this->assertSame(['code', 'message', 'pointer', 'details'], array_keys($response->json('error.data')));

        return $response;
    }

    public function test_an_older_app_shakes_hands_and_works()
    {
        $token = $this->connected();

        $this->sendMcp($token, self::INITIALIZE)
            ->assertOk()
            ->assertHeaderMissing('Mcp-Session-Id')
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('id', 0)
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.serverInfo.name', 'StarSystem')
            ->assertJsonMissingPath('result.resultType');

        $header = ['MCP-Protocol-Version' => '2025-06-18', 'Mcp-Session-Id' => 'made-up'];
        $accepted = $this->sendMcp($token, '{"jsonrpc":"2.0","method":"notifications/initialized"}', $header)->assertStatus(202);
        $this->assertSame('', $accepted->getContent());

        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', $this->sendMcp($token, self::PING, $header)->assertOk()->getContent());

        $tools = $this->sendMcp($token, '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}', $header)->assertOk()->json('result.tools');
        $this->assertSame(['describe_site', 'find_entries', 'read_entry'], array_column($tools, 'name'));

        $called = $this->sendMcp($token, '{"jsonrpc":"2.0","id":"a","method":"tools/call","params":{"name":"describe_site","arguments":{}}}', $header)->assertOk();
        $called->assertJsonPath('id', 'a')->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.site_content.models.0.name', 'posts');

        // To an older app a 404 would mean that its session is over.
        $this->sendMcp($token, '{"jsonrpc":"2.0","id":3,"method":"prompts/list"}', $header)->assertOk()->assertJsonPath('error.code', -32601);
    }

    public function test_a_current_app_needs_no_handshake()
    {
        $token = $this->connected();

        $this->newest($token, 'server/discover')
            ->assertOk()
            ->assertJsonPath('result.resultType', 'complete')
            ->assertJsonPath('result.supportedVersions', ['2026-07-28', '2025-11-25', '2025-06-18'])
            ->assertJsonPath('result.cacheScope', 'private');
        $this->newest($token, 'tools/list')->assertOk()->assertJsonCount(3, 'result.tools');
        $this->assertSame('posts', $this->tool($token, 'describe_site')['site_content']['models'][0]['name']);
        $this->newest($token, 'initialize')->assertNotFound()->assertJsonPath('error.code', -32601);

        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $this->meta()]]);
        $this->sendMcp($token, $body, ['MCP-Protocol-Version' => '2026-07-28'])->assertStatus(400)->assertJsonPath('error.code', -32020);
        $this->sendMcp($token, $body, ['MCP-Protocol-Version' => '2025-11-25', 'Mcp-Method' => 'tools/list'])->assertStatus(400)->assertJsonPath('error.code', -32020);
        $this->sendMcp($token, str_replace('2026-07-28', '2031-01-01', $body), ['MCP-Protocol-Version' => '2031-01-01', 'Mcp-Method' => 'tools/list'])
            ->assertStatus(400)->assertJsonPath('error.code', -32022)->assertJsonPath('error.data.requested', '2031-01-01');
        $this->sendMcp($token, self::PING, ['MCP-Protocol-Version' => '1999-01-01'])->assertStatus(400)->assertJsonPath('error.code', -32022);
    }

    public function test_without_a_working_key_the_app_is_told_where_to_sign_in()
    {
        $where = 'resource_metadata="https://bakery.example/.well-known/oauth-protected-resource/api/mcp", scope="content"';

        foreach ([self::INITIALIZE, self::PING, '{"jsonrpc":"2.0","id":2,"method":"tools/list"}', 'nonsense'] as $body) {
            $this->assertRefusal($this->sendMcp(null, $body), 401, 'key_required')->assertHeader('WWW-Authenticate', "Bearer {$where}");
        }

        // A key anywhere but in the header is no key.
        $token = $this->connected();
        $this->call('POST', "https://bakery.example/api/mcp?access_token={$token}", server: ['CONTENT_TYPE' => 'application/json'], content: self::PING)->assertUnauthorized();

        $this->assertRefusal($this->sendMcp('ssk_address_check', self::PING), 401, 'key_invalid')->assertHeader('WWW-Authenticate', "Bearer error=\"invalid_token\", {$where}");

        $key = ApiKey::query()->sole();
        $key->update(['expires_at' => now()->subDay()]);
        $this->assertRefusal($this->sendMcp($token, self::PING), 401, 'key_expired');
        $key->update(['expires_at' => null]);
        $this->sendMcp($token, self::PING)->assertOk();
        $this->keys()->revoke($key, $this->rina);
        $this->assertRefusal($this->sendMcp($token, self::PING), 401, 'key_revoked');
    }

    public function test_a_key_of_another_site_does_not_work_here()
    {
        config(['starsystem.multisite' => true]);
        $token = $this->connected();
        $this->asSite($this->makeSite('other.example'));
        app(AiAppsSwitch::class)->set(true);

        $this->assertRefusal($this->sendMcp($token, self::PING, root: 'https://other.example'), 401, 'key_invalid');
    }

    public function test_the_switch_http_other_websites_and_other_methods()
    {
        $token = $this->connected();
        Site::query()->whereKey($this->defaultSite()->id)->update(['domains' => json_encode(['bakery.example', 'www.bakery.example'])]);

        $this->assertRefusal($this->sendMcp($token, self::PING, root: 'http://bakery.example'), 403, 'permission_denied');
        $this->sendMcp($token, self::PING, root: 'http://localhost')->assertOk();

        foreach (['https://evil.example', 'http://bakery.example', 'null', 'https://bakery.example.evil.example'] as $origin) {
            $this->assertRefusal($this->sendMcp($token, self::PING, ['Origin' => $origin]), 403, 'permission_denied');
        }

        foreach (['https://bakery.example', 'https://www.bakery.example'] as $origin) {
            $this->sendMcp($token, self::PING, ['Origin' => $origin])->assertOk();
        }

        foreach (['GET', 'DELETE', 'PUT'] as $method) {
            $this->assertRefusal($this->sendMcp($token, '', method: $method), 405, 'method_not_allowed')->assertHeader('Allow', 'POST');
        }

        app(AiAppsSwitch::class)->set(false);
        $this->sendMcp($token, self::PING)->assertNotFound();
        $this->sendMcp(null, self::PING)->assertNotFound()->assertHeaderMissing('WWW-Authenticate');
        app(AiAppsSwitch::class)->set(true);
        $this->sendMcp($token, self::PING)->assertOk();
    }

    public function test_a_body_that_is_no_message()
    {
        $token = $this->connected();

        foreach ([
            '{"jsonrpc":' => -32700,
            '' => -32700,
            '[]' => -32600,
            '['.self::PING.']' => -32600,
            '{"id":1,"method":"ping"}' => -32600,
            '{"jsonrpc":"2.0","id":null,"method":"ping"}' => -32600,
            '{"jsonrpc":"2.0","id":1,"method":"ping","params":[1]}' => -32600,
        ] as $body => $code) {
            $this->sendMcp($token, $body)->assertStatus(400)->assertJsonPath('error.code', $code)->assertJsonPath('id', null);
        }

        $this->assertRefusal($this->sendMcp($token, self::PING, ['Content-Type' => 'text/plain']), 415, 'content_type_unsupported');
        $this->sendMcp($token, self::PING, ['Content-Type' => 'application/json; charset=utf-8'])->assertOk();
        $large = '{"jsonrpc":"2.0","id":1,"method":"ping","params":{"x":"'.str_repeat('a', 2 * 1024 * 1024).'"}}';
        $this->assertRefusal($this->sendMcp($token, $large), 413, 'request_too_large');
    }

    public function test_requests_share_the_limit_of_the_key()
    {
        config(['starsystem.api.requests_with_key' => 3]);
        $this->travelTo(now()->startOfMinute());
        $token = $this->connected();

        for ($n = 0; $n < 3; $n++) {
            $this->sendMcp($token, self::PING)->assertOk();
        }

        $this->assertRefusal($this->sendMcp($token, self::PING), 429, 'rate_limited')->assertHeader('Retry-After', '60');
        $this->sendMcp($this->connected(), self::PING)->assertOk();
    }

    public function test_the_tools_offered_follow_the_key_and_a_hidden_one_is_refused()
    {
        $names = fn (string $token) => array_column($this->newest($token, 'tools/list')->json('result.tools'), 'name');

        $this->assertSame(
            ['describe_site', 'find_entries', 'read_entry', 'create_entry', 'update_entry', 'propose_change', 'set_published', 'trash_entry', 'find_files', 'add_file_from_address', 'update_file'],
            $names($this->connected([Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE_OWN, Ability::ENTRIES_TRASH_OWN, Ability::ENTRIES_PUBLISH], [Ability::MEDIA_VIEW, Ability::MEDIA_UPLOAD, Ability::MEDIA_UPDATE])),
        );
        $this->assertSame(['describe_site', 'create_entry'], $names($this->connected([Ability::ENTRIES_CREATE])));
        $this->assertSame(['describe_site', 'find_files'], $names($this->token($this->rina, [Ability::MEDIA_VIEW])));

        // As the tools were written down, to the last word.
        $contract = json_decode((string) file_get_contents(app_path('AiApps/Tools/tools.json')));
        $this->assertSame(json_encode($contract->tools[0]), json_encode(json_decode((string) $this->newest($this->connected(), 'tools/list')->getContent())->result->tools[0]));

        $reader = $this->connected();
        $refused = $this->tool($reader, 'create_entry', ['model' => 'posts', 'fields' => (object) []]);
        $this->assertToolRefused($refused, 'permission_denied');
        $this->assertSame(['permission' => 'create'], $refused['details']);
        $this->newest($reader, 'tools/call', ['name' => 'delete_everything', 'arguments' => (object) []])->assertOk()->assertJsonPath('error.code', -32602);
    }

    public function test_the_page_check_is_offered_only_while_something_checks_pages()
    {
        $reader = $this->connected();
        $editor = $this->connected([Ability::ENTRIES_CREATE]);
        $names = fn (string $token) => array_column($this->newest($token, 'tools/list')->json('result.tools'), 'name');

        // Without a check it is as unknown as any other name.
        $this->assertNotContains('check_pages', $names($reader));
        $this->newest($reader, 'tools/call', ['name' => 'check_pages', 'arguments' => (object) ['model' => 'posts']])
            ->assertOk()->assertJsonPath('error.code', -32602)->assertJsonPath('error.message', 'Unknown tool: check_pages');

        $this->attachCheck();

        $this->assertSame(['describe_site', 'find_entries', 'read_entry', 'check_pages'], $names($reader));
        $this->assertSame(['describe_site', 'create_entry'], $names($editor));
        $this->assertToolRefused($this->tool($editor, 'check_pages', ['model' => 'posts']), 'permission_denied');
    }

    public function test_the_website_module_supplies_the_page_check()
    {
        $reader = $this->connected();
        $this->loadWebsiteModule();

        $this->assertContains('check_pages', array_column($this->newest($reader, 'tools/list')->json('result.tools'), 'name'));
    }

    public function test_no_wording_names_a_tool_the_key_cannot_call()
    {
        $this->attachCheck();
        $all = array_column(json_decode((string) file_get_contents(app_path('AiApps/Tools/tools.json')))->tools, 'name');
        $keys = [
            ...array_map(fn (string $ability) => $this->connected([$ability]), [
                KeyAbility::ENTRIES_VIEW_PUBLISHED, Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE, Ability::ENTRIES_TRASH,
            ]),
            $this->connected([Ability::ENTRIES_UPDATE, Ability::ENTRIES_PUBLISH]),
            ...array_map(fn (string $ability) => $this->token($this->rina, [$ability]), [Ability::MEDIA_VIEW, Ability::MEDIA_UPLOAD, Ability::MEDIA_UPDATE]),
        ];

        foreach ($keys as $key) {
            $tools = $this->newest($key, 'tools/list')->assertOk()->json('result.tools');
            $said = json_encode($tools).$this->sendMcp($key, self::INITIALIZE)->json('result.instructions');

            foreach (array_diff($all, array_column($tools, 'name')) as $hidden) {
                $this->assertStringNotContainsString($hidden, $said);
            }
        }

        $editor = $this->sendMcp($this->connected([Ability::ENTRIES_UPDATE]), self::INITIALIZE);
        $this->assertStringContainsString('use propose_change.', $editor->json('result.instructions'));
    }

    public function test_the_tools_that_change_an_entry_say_how_blocks_are_sent()
    {
        $tools = array_column($this->newest($this->connected([Ability::ENTRIES_UPDATE]), 'tools/list')->json('result.tools'), null, 'name');

        foreach (['update_entry', 'propose_change'] as $name) {
            $this->assertStringContainsString('A block that is left out is removed', $tools[$name]['inputSchema']['properties']['fields']['description']);
        }
    }

    public function test_wrong_arguments_are_named()
    {
        $token = $this->connected();

        foreach ([
            ['find_entries', [], '/arguments/model', 'missing'],
            ['find_entries', ['model' => 'posts', 'colour' => 'red'], '/arguments/colour', 'The arguments are model, text'],
            ['find_entries', ['model' => 7], '/arguments/model', 'a text'],
            ['find_entries', ['model' => 'posts', 'limit' => 26], '/arguments/limit', 'at most 25'],
            ['find_entries', ['model' => 'posts', 'limit' => '10'], '/arguments/limit', 'a whole number'],
            ['find_entries', ['model' => 'posts', 'text' => 'a'], '/arguments/text', 'at least 2 characters'],
            ['find_entries', ['model' => 'posts', 'where' => [['field' => 'price', 'operator' => 'like', 'value' => 1]]], '/arguments/where/0/operator', 'one of eq'],
            ['find_entries', ['model' => 'posts', 'where' => [['field' => 'price', 'operator' => 'eq']]], '/arguments/where/0/value', 'missing'],
            ['read_entry', ['model' => 'posts', 'id' => 1, 'from' => 5], '/arguments/field', '"from" needs "field"'],
            ['describe_site', ['models' => []], '/arguments/models', 'at least 1'],
        ] as [$tool, $arguments, $pointer, $says]) {
            $answer = $this->tool($token, $tool, $arguments);
            $this->assertToolRefused($answer, 'request_malformed', $pointer);
            $this->assertStringContainsString($says, $answer['message']);
        }

        $this->assertToolRefused($this->tool($token, 'describe_site', ['models' => ['posts', 'nothing']]), 'model_not_found', '/arguments/models/1');
        $this->assertToolRefused($this->tool($token, 'find_entries', ['model' => 'nothing']), 'model_not_found', '/arguments/model');
    }
}
