<?php

namespace Tests\Unit\AiApps;

use App\AiApps\SignIn\ClientDocument;
use App\AiApps\SignIn\ConnectRefused;
use App\AiApps\SignIn\ConnectRequest;
use App\AiApps\SignIn\SendBack;
use App\AiApps\SiteAddress;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConnectRequestTest extends TestCase
{
    private const BACK = 'https://claude.ai/api/mcp/auth_callback';

    /**
     * @param  array<string, mixed>  $change
     */
    private function read(array $change = [], string $back = self::BACK): ConnectRequest
    {
        return ConnectRequest::read([
            'client_id' => 'https://claude.ai/oauth/client',
            'redirect_uri' => $back,
            'response_type' => 'code',
            'state' => 'a b&c=d',
            'code_challenge' => str_repeat('A', 43),
            'code_challenge_method' => 'S256',
            'resource' => 'https://bakery.example/api/mcp',
            'scope' => 'content admin',
            ...$change,
        ], new ClientDocument('https://claude.ai/oauth/client', 'Claude', [$back]), SiteAddress::of(Request::create('https://bakery.example/admin/connect')));
    }

    public function test_a_good_request_goes_back_with_the_code_and_the_apps_own_state()
    {
        $request = $this->read();

        $this->assertSame(self::BACK.'?code=abc&state=a%20b%26c%3Dd&iss=https%3A%2F%2Fbakery.example', $request->withCode('abc'));
        $this->assertStringContainsString('error=access_denied', $request->denied());
        $this->assertSame('claude.ai', $request->host());
        $this->assertEquals($request, ConnectRequest::fromArray($request->toArray()));
    }

    public function test_state_and_resource_may_be_left_out_and_a_query_is_kept()
    {
        $request = $this->read(['state' => null, 'resource' => null], 'https://claude.ai/back?app=1');

        $this->assertSame('https://claude.ai/back?app=1&code=abc&iss=https%3A%2F%2Fbakery.example', $request->withCode('abc'));
        $this->assertSame('https://bakery.example/api/mcp', $request->resource);
    }

    public function test_the_browser_is_never_sent_to_an_address_the_app_does_not_list()
    {
        foreach (['https://evil.example/', null, ['https://claude.ai/api/mcp/auth_callback'], ''] as $address) {
            try {
                // Wrong in another way too, which must not send the browser anywhere either.
                $this->read(['redirect_uri' => $address, 'response_type' => 'token']);
                $this->fail('Accepted.');
            } catch (ConnectRefused $e) {
                $this->assertStringNotContainsString('evil', $e->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function mistakes(): array
    {
        return [
            'another way to answer' => [['response_type' => 'token'], 'unsupported_response_type'],
            'no way to answer' => [['response_type' => null], 'unsupported_response_type'],
            'no challenge' => [['code_challenge' => null], 'invalid_request'],
            'a short challenge' => [['code_challenge' => 'abc'], 'invalid_request'],
            'a challenge with other letters' => [['code_challenge' => str_repeat('=', 43)], 'invalid_request'],
            'a challenge in a list' => [['code_challenge' => [str_repeat('A', 43)]], 'invalid_request'],
            'a plain challenge' => [['code_challenge_method' => 'plain'], 'invalid_request'],
            'no method, which would mean plain' => [['code_challenge_method' => null], 'invalid_request'],
            'another site' => [['resource' => 'https://other.example/api/mcp'], 'invalid_target'],
            'another address of this site' => [['resource' => 'https://bakery.example/api/v1'], 'invalid_target'],
            'two sites' => [['resource' => ['https://bakery.example/api/mcp']], 'invalid_target'],
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('mistakes')]
    public function test_a_mistake_is_told_to_the_app(array $change, string $error)
    {
        try {
            $this->read($change);
            $this->fail('Accepted.');
        } catch (SendBack $e) {
            $this->assertStringStartsWith(self::BACK.'?', $e->url);
            parse_str((string) parse_url($e->url, PHP_URL_QUERY), $told);
            $this->assertSame([$error, 'a b&c=d', 'https://bakery.example'], [$told['error'], $told['state'], $told['iss']]);
            $this->assertArrayNotHasKey('code', $told);
        }
    }
}
