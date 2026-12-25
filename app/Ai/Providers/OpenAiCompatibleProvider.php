<?php

namespace App\Ai\Providers;

use App\Ai\AddressGuard;
use App\Ai\AiConnection;
use App\Ai\Answer;
use App\Ai\Prompt;
use Illuminate\Http\Client\PendingRequest;

/**
 * Any server that speaks OpenAI's chat completions format, which covers most
 * hosted models and the programs that run one locally.
 */
final class OpenAiCompatibleProvider implements Provider
{
    use SendsRequests;

    public function __construct(private readonly AddressGuard $addresses) {}

    public function ask(AiConnection $connection, Prompt $prompt): Answer
    {
        $address = (string) $connection->address;
        // Checked again on every request, since a name can point elsewhere later.
        $options = $this->addresses->check($address);
        $url = $address.'/chat/completions';
        $seconds = config()->integer('starsystem.ai.timeout');
        $started = microtime(true);

        $body = [
            'model' => $connection->model,
            // OpenAI renamed this one, and the servers that copied the format
            // mostly know the old name.
            (strtolower((string) parse_url($address, PHP_URL_HOST)) === 'api.openai.com' ? 'max_completion_tokens' : 'max_tokens') => $prompt->maxTokens,
            'messages' => [
                ['role' => 'system', 'content' => $prompt->system()],
                ['role' => 'user', 'content' => $this->content($prompt)],
            ],
        ];

        $format = ['response_format' => [
            'type' => 'json_schema',
            'json_schema' => ['name' => 'answer', 'strict' => true, 'schema' => $prompt->schema],
        ]];

        $response = $this->post($this->request($options, $seconds, $connection), $url, [...$body, ...$format]);

        // Some servers don't know that format and refuse the whole request.
        // The instructions carry the schema too, so ask once more without it,
        // in the time that is left.
        if (in_array($response->status(), [400, 422], true)) {
            $left = $seconds - (microtime(true) - $started);
            $response = $this->post($this->request($options, $left, $connection), $url, $body);
        }

        $this->assertAnswered($response);

        $choice = $response->json('choices.0');
        $choice = is_array($choice) ? $choice : [];
        $reason = $choice['finish_reason'] ?? null;

        if ($reason === 'content_filter' || ! empty($choice['message']['refusal'])) {
            throw $this->refused();
        }

        if ($reason === 'length') {
            throw $this->cutOff();
        }

        $text = $choice['message']['content'] ?? null;

        if (! is_string($text) || trim($text) === '') {
            throw $this->noAnswer();
        }

        return new Answer($text, (int) $response->json('usage.prompt_tokens'), (int) $response->json('usage.completion_tokens'));
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function request(array $options, float $seconds, AiConnection $connection): PendingRequest
    {
        $http = $this->http($options, $seconds);
        $key = $connection->key();

        return $key === null ? $http : $http->withToken($key);
    }

    /**
     * @return string|list<array<string, mixed>>
     */
    private function content(Prompt $prompt): string|array
    {
        // Plain text where there is no picture, since a text-only server may
        // not read the list form.
        if ($prompt->picture === null) {
            return $prompt->message();
        }

        return [
            ['type' => 'image_url', 'image_url' => ['url' => "data:{$prompt->picture->mime};base64,{$prompt->picture->base64()}"]],
            ['type' => 'text', 'text' => $prompt->message()],
        ];
    }
}
