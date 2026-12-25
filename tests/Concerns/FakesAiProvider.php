<?php

namespace Tests\Concerns;

use App\Ai\AddressGuard;
use App\Ai\AiConnection;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Connects the current site to a provider and answers in its place, so no
 * test ever reaches a real one.
 */
trait FakesAiProvider
{
    protected const AI_ADDRESS = 'https://models.example.com/v1';

    /**
     * @param  array<string, mixed>  $with
     */
    protected function connectAi(array $with = []): AiConnection
    {
        Http::preventStrayRequests();

        return AiConnection::create([
            'provider' => AiConnection::ANTHROPIC,
            'api_key' => 'sk-test-secret',
            'model' => 'claude-opus-5-6',
            'monthly_limit' => 100,
            ...$with,
        ]);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    protected function connectCompatible(array $with = []): AiConnection
    {
        $this->resolvesTo('93.184.215.14');

        return $this->connectAi(['provider' => AiConnection::OPENAI_COMPATIBLE, 'address' => self::AI_ADDRESS, 'model' => 'small-model', ...$with]);
    }

    protected function resolvesTo(string ...$ips): void
    {
        $this->app->instance(AddressGuard::class, new AddressGuard(fn () => array_values($ips)));
    }

    /**
     * @param  array<string, mixed>|string  $answer  The JSON the model writes, or its raw text.
     */
    protected function anthropicAnswer(array|string $answer, string $stopReason = 'end_turn'): PromiseInterface
    {
        return Http::response([
            'type' => 'message',
            'stop_reason' => $stopReason,
            'content' => [
                ['type' => 'thinking', 'thinking' => ''],
                ['type' => 'text', 'text' => is_string($answer) ? $answer : json_encode($answer)],
            ],
            'usage' => ['input_tokens' => 120, 'output_tokens' => 30],
        ]);
    }

    /**
     * @param  array<string, mixed>|string  $answer
     */
    protected function compatibleAnswer(array|string $answer, string $finishReason = 'stop'): PromiseInterface
    {
        return Http::response([
            'choices' => [['finish_reason' => $finishReason, 'message' => ['role' => 'assistant', 'content' => is_string($answer) ? $answer : json_encode($answer)]]],
            'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 20],
        ]);
    }

    /**
     * The only request that went out.
     */
    protected function sentToAi(): Request
    {
        Http::assertSentCount(1);

        return Http::recorded()[0][0];
    }
}
