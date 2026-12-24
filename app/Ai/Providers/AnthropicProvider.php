<?php

namespace App\Ai\Providers;

use App\Ai\AiConnection;
use App\Ai\Answer;
use App\Ai\Prompt;

/**
 * Anthropic's Messages API.
 */
final class AnthropicProvider implements Provider
{
    use SendsRequests;

    private const URL = 'https://api.anthropic.com/v1/messages';

    private const VERSION = '2026-10-21';

    /** Models that can hand a request their safety check declined to another model, within the same call. */
    private const WITH_FALLBACK = [
        'claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-6', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-6', 'claude-sonnet-5-5',
    ];

    public function ask(AiConnection $connection, Prompt $prompt): Answer
    {
        $http = $this->http(['allow_redirects' => false], config()->integer('starsystem.ai.timeout'))
            ->withHeaders(['x-api-key' => (string) $connection->key(), 'anthropic-version' => self::VERSION]);

        $output = ['format' => ['type' => 'json_schema', 'schema' => $prompt->schema]];

        // Little thinking, so the answer arrives before a shared host gives
        // up on the request. This older model has no such setting.
        if (! str_starts_with($connection->model, 'claude-haiku-4-5')) {
            $output['effort'] = 'low';
        }

        $body = [
            'model' => $connection->model,
            'max_tokens' => $prompt->maxTokens,
            'system' => $prompt->system(),
            'messages' => [['role' => 'user', 'content' => $this->content($prompt)]],
            'output_config' => $output,
        ];

        if (in_array($connection->model, self::WITH_FALLBACK, true)) {
            $http->withHeaders(['anthropic-beta' => 'server-side-fallback-2026-07-01']);
            $body['fallbacks'] = 'default';
        }

        $response = $this->post($http, self::URL, $body);
        $this->assertAnswered($response);

        // Only a turn the model ended itself is a whole answer.
        match ($response->json('stop_reason')) {
            'end_turn' => null,
            'refusal' => throw $this->refused(),
            'max_tokens', 'model_context_window_exceeded' => throw $this->cutOff(),
            default => throw $this->noAnswer(),
        };

        $texts = array_filter(
            (array) $response->json('content'),
            fn ($block) => is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null) && trim($block['text']) !== '',
        );

        if ($texts === []) {
            throw $this->noAnswer();
        }

        return new Answer(
            end($texts)['text'],
            (int) $response->json('usage.input_tokens'),
            (int) $response->json('usage.output_tokens'),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function content(Prompt $prompt): array
    {
        $text = ['type' => 'text', 'text' => $prompt->message()];

        if ($prompt->picture === null) {
            return [$text];
        }

        return [[
            'type' => 'image',
            'source' => ['type' => 'base64', 'media_type' => $prompt->picture->mime, 'data' => $prompt->picture->base64()],
        ], $text];
    }
}
