<?php

namespace Tests\Unit\AiApps;

use App\AiApps\SignIn\ClientDocument;
use App\AiApps\SignIn\ConnectRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ClientDocumentTest extends TestCase
{
    private const ID = 'https://claude.ai/oauth/mcp-oauth-client-metadata';

    /**
     * @param  array<string, mixed>  $change
     */
    private function read(array $change = []): ClientDocument
    {
        return ClientDocument::read(self::ID, (string) json_encode([
            'client_id' => self::ID,
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
            'token_endpoint_auth_method' => 'none',
            ...$change,
        ]));
    }

    public function test_only_a_plain_https_address_with_a_path_names_an_app()
    {
        foreach ([self::ID, 'https://chatgpt.com/oauth/client.json', 'https://app.example:443/a?b=c'] as $good) {
            $this->assertTrue(ClientDocument::isClientId($good), $good);
        }

        foreach ([
            'claude', '', 'http://claude.ai/oauth', 'https://claude.ai', 'https://claude.ai:8443/oauth', 'https://me:pw@claude.ai/oauth',
            'https://me@claude.ai/oauth', 'https://claude.ai/oauth#x', 'https://claude.ai/a/../b', 'https://claude.ai/a/%2e%2E/b', 'https://claude.ai/./b',
            'https://claude.ai/a b', "https://claude.ai/a\n", 'https://claude.ai\@evil.example/a', 'https://clаude.ai/a', 'javascript:alert(1)',
            'https://claude.ai/'.str_repeat('a', 2048),
        ] as $bad) {
            $this->assertFalse(ClientDocument::isClientId($bad), $bad);
        }
    }

    public function test_it_reads_a_name_and_where_to_go_back_to()
    {
        $app = $this->read();

        $this->assertSame(['Claude', 'claude.ai'], [$app->name, $app->host()]);
        $this->assertTrue($app->allows('https://claude.ai/api/mcp/auth_callback'));
    }

    public function test_a_name_can_not_hide_or_turn_around_text()
    {
        $this->assertSame('Claude ia.edualc', $this->read(['client_name' => "Claude\u{202E}ia.edualc"])->name);
        $this->assertSame('A B', $this->read(['client_name' => "\u{200B}A\n\n\u{00A0}B\0"])->name);
        $this->assertSame(60, mb_strlen($this->read(['client_name' => str_repeat('é', 500)])->name));
        $this->assertSame('claude.ai', $this->read(['client_name' => " \u{200B} "])->name);
        $this->assertSame('claude.ai', $this->read(['client_name' => ['x']])->name);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function refused(): array
    {
        return [
            'another app\'s document' => [['client_id' => self::ID.'/']],
            'no name of its own' => [['client_id' => null]],
            'no address to go back to' => [['redirect_uris' => []]],
            'an address that is not in a list' => [['redirect_uris' => 'https://claude.ai/api/mcp/auth_callback']],
            'only addresses nobody may be sent to' => [['redirect_uris' => ['http://claude.ai/x', 'javascript:alert(1)', 'cursor://x/y', 'https://a@b.example/', 'https://claude.ai/#x', 'https://claude.ai\@evil.example/', 7]]],
            'a secret of its own' => [['token_endpoint_auth_method' => 'client_secret_basic']],
            'a signature' => [['token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_methods_supported' => ['private_key_jwt']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('refused')]
    public function test_a_document_that_can_not_be_accepted(array $change)
    {
        $this->expectException(ConnectRefused::class);
        $this->read($change);
    }

    public function test_something_that_is_no_document_is_refused()
    {
        foreach (['', 'nope', '[]', '"x"', '<html></html>', 'null'] as $json) {
            try {
                ClientDocument::read(self::ID, $json);
                $this->fail("{$json} was accepted.");
            } catch (ConnectRefused) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_app_that_prefers_a_signature_but_can_do_without_is_accepted()
    {
        $this->read(['token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt']]);
        $this->read(['token_endpoint_auth_method' => null]);

        $this->addToAssertionCount(2);
    }

    public function test_an_address_has_to_match_letter_for_letter()
    {
        $app = $this->read();

        foreach ([
            'https://claude.ai/api/mcp/auth_callback/', 'https://claude.ai/api/mcp/auth_callback?x=1', 'https://claude.ai/api/mcp/AUTH_callback',
            'https://claude.ai:443/api/mcp/auth_callback', 'http://claude.ai/api/mcp/auth_callback', 'https://claude.ai.evil.example/api/mcp/auth_callback',
            'https://claude.ai/api/mcp/auth_callback#x', 'http://localhost/api/mcp/auth_callback', '',
        ] as $other) {
            $this->assertFalse($app->allows($other), $other);
        }
    }

    public function test_a_program_on_the_persons_computer_may_use_any_port()
    {
        $app = $this->read(['redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1:7777/callback', 'http://[::1]/callback']]);

        foreach (['http://localhost:3118/callback', 'http://localhost/callback', 'http://127.0.0.1:51234/callback', 'http://127.0.0.1/callback', 'http://[::1]:9/callback'] as $good) {
            $this->assertTrue($app->allows($good), $good);
        }

        foreach ([
            'http://localhost:3118/other', 'http://localhost:3118/callback?x=1', 'https://localhost:3118/callback', 'http://localhost.evil.example:1/callback',
            'http://localhost:1@evil.example/callback', 'http://127.0.0.2:1/callback', 'http://localhost:3118.evil.example/callback', 'http://localhost:123456/callback',
        ] as $bad) {
            $this->assertFalse($app->allows($bad), $bad);
        }
    }
}
