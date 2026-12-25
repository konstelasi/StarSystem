<?php

namespace Tests\Feature\Ai;

use App\Ai\AiConnection;
use App\Ai\AiException;
use App\Ai\AiUsage;
use App\Ai\Assistant;
use App\Ai\Prompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CrossSite;
use Tests\Concerns\FakesAiProvider;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use CrossSite, FakesAiProvider, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
    }

    private function ask(): string
    {
        return app(Assistant::class)->text(new Prompt('Shorten the text.', ['text' => 'A long story'], Prompt::textSchema()));
    }

    private function assertFails(string $words): void
    {
        try {
            $this->ask();
            $this->fail('The request should not have given an answer.');
        } catch (AiException $e) {
            $this->assertStringContainsString($words, $e->getMessage());
        }
    }

    public function test_nothing_is_sent_for_a_site_without_a_connection()
    {
        Http::fake();

        $this->assertFails('isn\'t set up');
        Http::assertNothingSent();
        $this->assertSame(0, app(AiUsage::class)->thisMonth()['requests']);
    }

    public function test_a_connection_belongs_to_one_site()
    {
        $this->assertInvisibleAcrossSites(
            $this->defaultSite(),
            $this->makeSite('other.example.com'),
            fn () => $this->connectAi(),
            fn () => (int) app(Assistant::class)->connected(),
        );
    }

    public function test_the_key_is_encrypted_in_the_table_and_left_out_of_every_array()
    {
        $connection = $this->connectAi();

        $this->assertStringNotContainsString('sk-test', (string) DB::table('ss_ai_connections')->value('api_key'));
        $this->assertSame('sk-test-secret', AiConnection::query()->firstOrFail()->key());
        $this->assertStringNotContainsString('sk-test', $connection->toJson());
    }

    public function test_a_key_from_another_install_asks_to_be_entered_again()
    {
        $this->connectAi();
        DB::table('ss_ai_connections')->update(['api_key' => 'not something this install encrypted']);
        Http::fake();

        $this->assertFails('can\'t be read any more');
        Http::assertNothingSent();
    }

    public function test_anthropic_is_asked_in_its_own_format_and_the_answer_is_counted()
    {
        $this->connectAi();
        Http::fake(['api.anthropic.com/*' => $this->anthropicAnswer(['text' => ' Short. '])]);

        $this->assertSame('Short.', $this->ask());

        $request = $this->sentToAi();
        $this->assertSame('https://api.anthropic.com/v1/messages', $request->url());
        $this->assertTrue($request->hasHeader('x-api-key', 'sk-test-secret'));
        $this->assertTrue($request->hasHeader('anthropic-version', '2026-10-21'));
        $this->assertSame('claude-opus-5-6', $request['model']);
        $this->assertSame('json_schema', $request['output_config']['format']['type']);
        $this->assertSame('low', $request['output_config']['effort']);
        $this->assertSame('default', $request['fallbacks']);
        $this->assertArrayNotHasKey('tools', $request->data());
        // What a person wrote travels as data and never in the instructions.
        $this->assertStringNotContainsString('A long story', $request['system']);
        $this->assertSame(['text' => 'A long story'], json_decode($request['messages'][0]['content'][0]['text'], true));

        $this->assertSame(['requests' => 1, 'inputTokens' => 120, 'outputTokens' => 30], app(AiUsage::class)->thisMonth());
    }

    public function test_a_model_without_the_newer_options_is_asked_without_them()
    {
        $this->connectAi(['model' => 'claude-haiku-4-5']);
        Http::fake(['*' => $this->anthropicAnswer(['text' => 'Short.'])]);

        $this->ask();

        $this->assertArrayNotHasKey('effort', $this->sentToAi()['output_config']);
        $this->assertArrayNotHasKey('fallbacks', $this->sentToAi()->data());
    }

    public function test_a_compatible_server_is_asked_in_the_chat_format()
    {
        $this->connectCompatible();
        Http::fake(['*' => $this->compatibleAnswer("```json\n{\"text\": \"Short.\"}\n```")]);

        $this->assertSame('Short.', $this->ask());

        $request = $this->sentToAi();
        $this->assertSame(self::AI_ADDRESS.'/chat/completions', $request->url());
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer sk-test-secret'));
        $this->assertSame(['system', 'user'], array_column($request['messages'], 'role'));
        $this->assertArrayHasKey('max_tokens', $request->data());
        $this->assertSame(['requests' => 1, 'inputTokens' => 80, 'outputTokens' => 20], app(AiUsage::class)->thisMonth());
    }

    public function test_a_server_of_ones_own_can_go_without_a_key()
    {
        $this->connectCompatible(['api_key' => null]);
        Http::fake(['*' => $this->compatibleAnswer(['text' => 'Short.'])]);

        $this->ask();

        $this->assertFalse($this->sentToAi()->hasHeader('Authorization'));
    }

    public function test_a_server_that_does_not_know_the_answer_format_is_asked_once_more_without_it()
    {
        $this->connectCompatible();
        Http::fake(fn (Request $request) => isset($request['response_format'])
            ? Http::response(['error' => ['message' => 'Unknown field response_format']], 400)
            : $this->compatibleAnswer(['text' => 'Short.']));

        $this->assertSame('Short.', $this->ask());
        Http::assertSentCount(2);
    }

    public function test_an_address_that_moved_to_a_private_network_is_not_contacted()
    {
        $this->connectCompatible();
        $this->resolvesTo('10.0.0.5');
        Http::fake();

        $this->assertFails('private or local network');
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unfinishedAnswers(): array
    {
        return [
            'a refusal' => ['refusal', 'declined'],
            'a cut-off answer' => ['max_tokens', 'cut off'],
            'a shape that failed' => ['schema_enforcement_failed', 'without any text'],
        ];
    }

    #[DataProvider('unfinishedAnswers')]
    public function test_an_answer_that_is_not_whole_is_not_used(string $stopReason, string $words)
    {
        $this->connectAi();
        Http::fake(['*' => $this->anthropicAnswer(['text' => 'Half'], $stopReason)]);

        $this->assertFails($words);
    }

    public function test_a_compatible_server_can_refuse_or_run_out_too()
    {
        $this->connectCompatible();
        Http::fakeSequence()->pushResponse($this->compatibleAnswer(['text' => 'x'], 'content_filter'))->pushResponse($this->compatibleAnswer(['text' => 'x'], 'length'));

        $this->assertFails('declined');
        $this->assertFails('cut off');
    }

    public function test_an_answer_that_is_not_the_asked_shape_is_not_used()
    {
        $this->connectAi();
        Http::fakeSequence()
            ->pushResponse($this->anthropicAnswer('Here is your text!'))
            ->pushResponse($this->anthropicAnswer(['words' => 'Short.']))
            ->pushResponse($this->anthropicAnswer(['text' => ['a', 'list']]));

        $this->assertFails('can\'t read');
        $this->assertFails('nothing to suggest');
        $this->assertFails('nothing to suggest');
    }

    /**
     * @return array<string, array{int, array<string, string>, string}>
     */
    public static function failures(): array
    {
        return [
            'a wrong key' => [401, [], 'refused the key'],
            'an unknown model' => [404, [], 'doesn\'t know this model'],
            'a rate limit' => [429, ['retry-after' => '17'], 'in 17 seconds'],
            'a busy provider' => [529, [], 'busy'],
            'a redirect' => [302, ['Location' => 'http://10.0.0.5/'], 'doesn\'t follow'],
        ];
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('failures')]
    public function test_each_failure_says_what_it_was(int $status, array $headers, string $words)
    {
        $this->connectAi();
        Http::fake(['*' => Http::response(['error' => ['message' => 'Details']], $status, $headers)]);

        $this->assertFails($words);
    }

    public function test_a_timeout_says_so_still_counts_and_leaves_no_trace_in_the_log()
    {
        $this->connectAi();
        Log::spy();
        Http::fake(['*' => Http::failedConnection('cURL error 28: Operation timed out after 20001 milliseconds')]);

        $this->assertFails('took too long');
        $this->assertSame(1, app(AiUsage::class)->thisMonth()['requests']);
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_the_monthly_limit_stops_requests_until_the_next_month()
    {
        $this->travelTo('2026-12-25 10:00:00');
        $this->connectAi(['monthly_limit' => 2]);
        Http::fake(['*' => $this->anthropicAnswer(['text' => 'Short.'])]);

        $this->ask();
        $this->ask();
        $this->assertFails('used its 2 AI requests');
        Http::assertSentCount(2);

        $this->travelTo('2027-01-01 00:00:01');
        $this->assertSame('Short.', $this->ask());
    }
}
