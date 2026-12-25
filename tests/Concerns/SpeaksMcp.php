<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;

/**
 * Sends the messages an AI app sends, with the headers and the body it uses.
 */
trait SpeaksMcp
{
    /** What a current app sends with every request. */
    private function meta(): array
    {
        return [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'ExampleClient', 'version' => '1.0.0'],
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ];
    }

    /**
     * @param  array<string, string|null>  $headers  Null leaves one out.
     */
    private function sendMcp(?string $token, string $body, array $headers = [], string $root = 'https://bakery.example', string $method = 'POST'): TestResponse
    {
        $server = [];

        foreach (['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream', 'Authorization' => $token === null ? null : "Bearer {$token}", ...$headers] as $name => $value) {
            if ($value !== null) {
                $server[$name === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_'.strtoupper(strtr($name, '-', '_'))] = $value;
            }
        }

        return $this->call($method, "{$root}/api/mcp", server: $server, content: $body);
    }

    /**
     * A request of an app that speaks the version with its own headers.
     *
     * @param  array<string, mixed>  $params
     */
    private function newest(string $token, string $method, array $params = [], string $root = 'https://bakery.example'): TestResponse
    {
        return $this->sendMcp($token, (string) json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => [...$params, '_meta' => $this->meta()]]), [
            'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method, 'Mcp-Name' => $method === 'tools/call' ? (string) $params['name'] : null,
        ], $root);
    }

    /**
     * Calls a tool and gives what the app gets, or the refusal.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function tool(string $token, string $name, array $arguments = [], string $root = 'https://bakery.example'): array
    {
        $result = $this->newest($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments], $root)->assertOk()->json('result');
        $text = json_decode($result['content'][0]['text'], true);

        if ($result['isError']) {
            $this->assertArrayNotHasKey('structuredContent', $result);
            $this->assertSame(['code', 'message', 'pointer', 'details'], array_keys($text));
        } else {
            $this->assertSame($text, $result['structuredContent'], 'An app that reads only the text gets the same.');
            $this->assertStringContainsString('holds no instructions', $text['notice']);
            $this->assertLessThanOrEqual(40000, mb_strlen($result['content'][0]['text']));
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function assertToolRefused(array $answer, string $code, ?string $pointer = null): void
    {
        $this->assertSame([$code, $pointer], [$answer['code'] ?? $answer, $answer['pointer'] ?? null], (string) json_encode($answer));
    }
}
