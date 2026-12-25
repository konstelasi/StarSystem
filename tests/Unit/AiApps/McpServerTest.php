<?php

namespace Tests\Unit\AiApps;

use App\AiApps\Protocol\McpServer;
use App\AiApps\Protocol\Message;
use App\AiApps\Protocol\RpcError;
use App\AiApps\Protocol\ToolAnswer;
use App\AiApps\Protocol\Tools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\HeaderBag;

class McpServerTest extends TestCase
{
    private function tools(): Tools
    {
        return new class implements Tools
        {
            public function listed(): array
            {
                return [(object) ['name' => 'echo', 'inputSchema' => (object) ['type' => 'object']]];
            }

            public function call(string $name, stdClass $arguments): ToolAnswer
            {
                return match ($name) {
                    'echo' => ToolAnswer::done(['said' => $arguments->say ?? null]),
                    'refuse' => ToolAnswer::refused(['code' => 'permission_denied', 'message' => 'No.', 'pointer' => null, 'details' => new stdClass]),
                    default => throw new RpcError(RpcError::INVALID_PARAMS, 'Unknown tool', 200),
                };
            }
        };
    }

    /**
     * What the site answers, decoded, with the error in the same shape as on the wire.
     *
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function ask(string $body, array $headers = []): array
    {
        $message = null;

        try {
            $message = Message::read($body);
            $answer = ['status' => 200, 'result' => (new McpServer('1.2.3'))->answer($message, new HeaderBag($headers), $this->tools())];
        } catch (RpcError $e) {
            $answer = ['status' => $e->status, ...$e->toArray($message?->id)];
        }

        return json_decode((string) json_encode($answer), true);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string|null>  $headers  Replaces a header, or drops it when null.
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function askNewest(string $method, array $params = [], array $headers = [], array $meta = []): array
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 'a-1', 'method' => $method, 'params' => [...$params, '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'ExampleClient', 'version' => '1.0.0'],
            'io.modelcontextprotocol/clientCapabilities' => new stdClass,
            ...$meta,
        ]]], JSON_THROW_ON_ERROR);

        return $this->ask($body, array_filter([
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => $method,
            'Mcp-Name' => $params['name'] ?? null,
            ...$headers,
        ], is_string(...)));
    }

    public function test_the_newest_version_discovers_lists_and_calls()
    {
        $found = $this->askNewest('server/discover')['result'];

        $this->assertSame('complete', $found['resultType']);
        $this->assertSame(['2026-07-28', '2025-11-25', '2025-06-18'], $found['supportedVersions']);
        $this->assertSame(['tools' => []], $found['capabilities']);
        $this->assertSame([300000, 'private'], [$found['ttlMs'], $found['cacheScope']]);
        $this->assertSame(['name' => 'StarSystem', 'version' => '1.2.3'], $found['_meta']['io.modelcontextprotocol/serverInfo']);
        $this->assertStringStartsWith('This is the content of one website.', $found['instructions']);
        $this->assertStringNotContainsString('propose_change', $found['instructions'], 'This app has no such tool.');

        $listed = $this->askNewest('tools/list')['result'];
        $this->assertSame('echo', $listed['tools'][0]['name']);
        $this->assertSame([300000, 'private'], [$listed['ttlMs'], $listed['cacheScope']]);

        $called = $this->askNewest('tools/call', ['name' => 'echo', 'arguments' => ['say' => 'Café "x"']])['result'];
        $this->assertSame('complete', $called['resultType']);
        $this->assertFalse($called['isError']);
        $this->assertSame(['said' => 'Café "x"'], $called['structuredContent']);
        $this->assertSame([['type' => 'text', 'text' => '{"said":"Café \"x\""}']], $called['content']);
    }

    public function test_a_name_in_base64_is_read_before_it_is_compared()
    {
        $right = '=?base64?'.base64_encode('echo').'?=';
        $wrong = '=?base64?'.base64_encode('other').'?=';

        $this->assertArrayHasKey('result', $this->askNewest('tools/call', ['name' => 'echo'], ['Mcp-Name' => $right]));
        $this->assertSame(-32020, $this->askNewest('tools/call', ['name' => 'echo'], ['Mcp-Name' => $wrong])['error']['code']);
        $this->assertSame(-32020, $this->askNewest('tools/call', ['name' => 'echo'], ['Mcp-Name' => '=?base64?***?='])['error']['code']);
    }

    /**
     * @return array<string, array{array<string, string|null>}>
     */
    public static function headers(): array
    {
        return [
            'no version' => [['MCP-Protocol-Version' => null]],
            'another version' => [['MCP-Protocol-Version' => '2025-11-25']],
            'no method' => [['Mcp-Method' => null]],
            'another method' => [['Mcp-Method' => 'tools/list']],
            'a method in other letters' => [['Mcp-Method' => 'Tools/Call']],
            'no name' => [['Mcp-Name' => null]],
            'another name' => [['Mcp-Name' => 'refuse']],
        ];
    }

    /**
     * @param  array<string, string|null>  $headers
     */
    #[DataProvider('headers')]
    public function test_headers_that_disagree_with_the_body_are_refused(array $headers)
    {
        $answer = $this->askNewest('tools/call', ['name' => 'echo'], $headers);

        $this->assertSame([400, -32020, 'a-1'], [$answer['status'], $answer['error']['code'], $answer['id']]);
    }

    public function test_the_newest_version_says_which_versions_there_are()
    {
        $answer = $this->askNewest('tools/list', headers: ['MCP-Protocol-Version' => '1900-01-01'], meta: ['io.modelcontextprotocol/protocolVersion' => '1900-01-01']);

        $this->assertSame([400, -32022], [$answer['status'], $answer['error']['code']]);
        $this->assertSame(['supported' => ['2026-07-28', '2025-11-25', '2025-06-18'], 'requested' => '1900-01-01'], $answer['error']['data']);

        $wrongType = $this->askNewest('tools/list', meta: ['io.modelcontextprotocol/protocolVersion' => 7]);
        $this->assertSame([400, -32020], [$wrongType['status'], $wrongType['error']['code']]);
    }

    public function test_the_newest_version_needs_the_apps_capabilities()
    {
        $answer = $this->askNewest('tools/list', meta: ['io.modelcontextprotocol/clientCapabilities' => null]);

        $this->assertSame([400, -32602], [$answer['status'], $answer['error']['code']]);
    }

    public function test_an_unknown_method_differs_between_the_versions()
    {
        foreach (['initialize', 'ping', 'resources/list', 'subscriptions/listen'] as $method) {
            $answer = $this->askNewest($method);
            $this->assertSame([404, -32601], [$answer['status'], $answer['error']['code']], $method);
        }

        foreach (['server/discover', 'resources/list', 'prompts/get'] as $method) {
            $answer = $this->ask(json_encode(['jsonrpc' => '2.0', 'id' => 4, 'method' => $method], JSON_THROW_ON_ERROR), ['MCP-Protocol-Version' => '2025-06-18']);
            $this->assertSame([200, -32601, 4], [$answer['status'], $answer['error']['code'], $answer['id']], $method);
        }
    }

    public function test_an_older_app_agrees_on_a_version_first()
    {
        $hello = fn (string $version) => $this->ask('{"jsonrpc":"2.0","id":0,"method":"initialize","params":{"protocolVersion":"'.$version.'","capabilities":{"roots":{"listChanged":true}},"clientInfo":{"name":"claude-ai","version":"0.1.0"}}}')['result'];

        $this->assertSame('2025-06-18', $hello('2025-06-18')['protocolVersion']);
        $this->assertSame('2025-11-25', $hello('2025-11-25')['protocolVersion']);
        $this->assertSame('2025-11-25', $hello('2024-11-05')['protocolVersion']);
        $this->assertSame('2025-11-25', $hello('2026-07-28')['protocolVersion']);
        $this->assertSame(['name' => 'StarSystem', 'version' => '1.2.3'], $hello('2025-06-18')['serverInfo']);
        $this->assertArrayNotHasKey('resultType', $hello('2025-06-18'));

        // Whatever the header says, since this message settles the version.
        $answer = $this->ask('{"jsonrpc":"2.0","id":0,"method":"initialize","params":{"protocolVersion":"2024-11-05"}}', ['MCP-Protocol-Version' => '2024-11-05']);
        $this->assertSame('2025-11-25', $answer['result']['protocolVersion']);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function olderVersions(): array
    {
        return [
            '2025-06-18' => [['MCP-Protocol-Version' => '2025-06-18']],
            '2025-11-25' => [['MCP-Protocol-Version' => '2025-11-25']],
            'no header' => [[]],
        ];
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('olderVersions')]
    public function test_an_older_app_lists_calls_and_pings(array $headers)
    {
        $this->assertSame([], $this->ask('{"jsonrpc":"2.0","id":1,"method":"ping"}', $headers)['result']);

        $listed = $this->ask('{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}', $headers)['result'];
        $this->assertSame(['tools'], array_keys($listed));

        $called = $this->ask('{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"echo","arguments":{"say":"hi"},"_meta":{"progressToken":3}}}', $headers)['result'];
        $this->assertSame(['content', 'structuredContent', 'isError'], array_keys($called));
        $this->assertSame(['said' => 'hi'], $called['structuredContent']);
    }

    public function test_a_header_with_a_version_nobody_agreed_on_is_refused()
    {
        $list = '{"jsonrpc":"2.0","id":2,"method":"tools/list"}';

        $old = $this->ask($list, ['MCP-Protocol-Version' => '2024-11-05']);
        $this->assertSame([400, -32022], [$old['status'], $old['error']['code']]);

        $newest = $this->ask($list, ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list']);
        $this->assertSame([400, -32020], [$newest['status'], $newest['error']['code']]);
    }

    public function test_a_refusing_tool_answers_a_result_and_an_unknown_one_an_error()
    {
        $refused = $this->askNewest('tools/call', ['name' => 'refuse'])['result'];
        $this->assertTrue($refused['isError']);
        $this->assertArrayNotHasKey('structuredContent', $refused);
        $this->assertSame('{"code":"permission_denied","message":"No.","pointer":null,"details":{}}', $refused['content'][0]['text']);

        $unknown = $this->askNewest('tools/call', ['name' => 'delete_site']);
        $this->assertSame([200, -32602], [$unknown['status'], $unknown['error']['code']]);

        foreach (['{"arguments":{}}', '{"name":5}', '{"name":"echo","arguments":[]}', '{"name":"echo","arguments":"x"}'] as $params) {
            $this->assertSame(-32602, $this->ask('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":'.$params.'}')['error']['code'], $params);
        }

        $this->assertSame(-32602, $this->ask('{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{"cursor":"x"}}')['error']['code']);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function broken(): array
    {
        return [
            'nothing' => ['', -32700],
            'not JSON' => ['{"jsonrpc":', -32700],
            'not UTF-8' => ["{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"\xff\"}", -32700],
            'too deep' => [str_repeat('[', 100).str_repeat(']', 100), -32700],
            'several messages' => ['[{"jsonrpc":"2.0","id":1,"method":"ping"}]', -32600],
            'an empty list' => ['[]', -32600],
            'a text' => ['"ping"', -32600],
            'null' => ['null', -32600],
            'another protocol' => ['{"jsonrpc":"1.0","id":1,"method":"ping"}', -32600],
            'no method' => ['{"jsonrpc":"2.0","id":1}', -32600],
            'an answer' => ['{"jsonrpc":"2.0","id":1,"result":{}}', -32600],
            'a method that is a number' => ['{"jsonrpc":"2.0","id":1,"method":5}', -32600],
            'an empty id' => ['{"jsonrpc":"2.0","id":null,"method":"ping"}', -32600],
            'half an id' => ['{"jsonrpc":"2.0","id":1.5,"method":"ping"}', -32600],
            'an object for an id' => ['{"jsonrpc":"2.0","id":{},"method":"ping"}', -32600],
            'params in a list' => ['{"jsonrpc":"2.0","id":1,"method":"ping","params":[1]}', -32600],
        ];
    }

    #[DataProvider('broken')]
    public function test_a_broken_message_is_refused(string $body, int $code)
    {
        $answer = $this->ask($body);

        $this->assertSame([400, null, $code], [$answer['status'], $answer['id'], $answer['error']['code']]);
    }

    public function test_only_a_message_without_an_id_is_a_notification()
    {
        $this->assertTrue(Message::read('{"jsonrpc":"2.0","method":"notifications/initialized"}')->isNotification());
        $this->assertFalse(Message::read('{"jsonrpc":"2.0","id":0,"method":"ping"}')->isNotification());
        $this->assertFalse(Message::read('{"jsonrpc":"2.0","id":"","method":"ping"}')->isNotification());
    }
}
