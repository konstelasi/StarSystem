<?php

namespace App\Ai;

use App\Ai\Providers\AnthropicProvider;
use App\Ai\Providers\OpenAiCompatibleProvider;
use App\Ai\Providers\Provider;
use Illuminate\Contracts\Container\Container;

/**
 * The one way out to a provider. Every AI feature asks here, so each request
 * is counted against the site's limit and none goes out for a site whose
 * owner hasn't connected a provider.
 *
 * What it returns is a suggestion for a person to look at. Nothing here or
 * behind it saves anything.
 */
class Assistant
{
    public function __construct(
        private readonly Container $container,
        private readonly AiUsage $usage,
    ) {}

    public function connected(): bool
    {
        return AiConnection::query()->exists();
    }

    /**
     * @return array<string, mixed> The answer's JSON object, whose values the caller still has to check.
     *
     * @throws AiException
     */
    public function ask(Prompt $prompt): array
    {
        $connection = AiConnection::query()->first()
            ?? throw AiException::because('AI help isn\'t set up for this site.');

        // Counted before it is sent and never given back, because a request
        // that fails can cost money too.
        if (! $this->usage->take($connection->monthly_limit)) {
            throw AiException::because("This site has used its {$connection->monthly_limit} AI requests for this month.");
        }

        $answer = $this->provider($connection)->ask($connection, $prompt);
        $this->usage->addTokens($answer->inputTokens, $answer->outputTokens);

        return $answer->json();
    }

    /**
     * The text of an answer that has only that.
     *
     * @throws AiException
     */
    public function text(Prompt $prompt): string
    {
        $text = $this->ask($prompt)['text'] ?? null;

        if (! is_string($text) || trim($text) === '') {
            throw AiException::because('The AI provider had nothing to suggest for this. Try wording it differently.');
        }

        return trim($text);
    }

    private function provider(AiConnection $connection): Provider
    {
        return $this->container->make(match ($connection->provider) {
            AiConnection::ANTHROPIC => AnthropicProvider::class,
            default => OpenAiCompatibleProvider::class,
        });
    }
}
