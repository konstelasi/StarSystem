<?php

namespace App\Ai\Providers;

use App\Ai\AiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * What the providers share: a request that gives up in time, and a plain
 * sentence for each way it can fail.
 */
trait SendsRequests
{
    /**
     * @param  array<string, mixed>  $options
     */
    private function http(array $options, float $seconds): PendingRequest
    {
        return Http::withOptions($options)
            ->acceptJson()
            ->connectTimeout((int) max(1, min(5, $seconds)))
            ->timeout((int) max(1, $seconds));
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws AiException
     */
    private function post(PendingRequest $http, string $url, array $body): Response
    {
        try {
            return $http->post($url, $body);
        } catch (ConnectionException $e) {
            throw AiException::because(
                str_contains($e->getMessage(), 'timed out')
                    ? 'The AI provider took too long to answer. Try again, or ask for something shorter.'
                    : 'StarSystem couldn\'t reach the AI provider. Try again in a moment.',
            );
        }
    }

    /**
     * @throws AiException unless the provider answered with a success
     */
    private function assertAnswered(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $wait = $response->header('retry-after');

        throw AiException::because(match (true) {
            $status === 401, $status === 403 => 'The AI provider refused the key. Ask whoever looks after AI help to check it.',
            $status === 402 => 'The account at the AI provider has a payment problem. Ask whoever looks after AI help to check it.',
            $status === 404 => 'The AI provider doesn\'t know this model or address. Ask whoever looks after AI help to check it.',
            $status === 413 => 'This is too large for the AI provider. Ask for something shorter.',
            $status === 429 => ctype_digit($wait) && (int) $wait > 0
                ? "The AI provider is limiting requests right now. Try again in {$wait} seconds."
                : 'The AI provider is limiting requests right now. Try again in a minute.',
            $status >= 300 && $status < 400 => 'The provider\'s address sends requests somewhere else, which StarSystem doesn\'t follow. Enter the address it leads to.',
            $status >= 500 => 'The AI provider has a problem or is busy. Try again in a few minutes.',
            default => 'The AI provider turned the request down. The model may not support this kind of help.',
        }, $this->detail($response));
    }

    /**
     * The provider's own words, cut short.
     */
    private function detail(Response $response): ?string
    {
        $message = $response->json('error.message') ?? $response->json('message');

        return is_string($message) && trim($message) !== '' ? Str::limit(Str::squish($message), 300) : null;
    }

    private function refused(): AiException
    {
        return AiException::because('The AI provider declined to answer this request. Try wording it differently.');
    }

    private function cutOff(): AiException
    {
        return AiException::because('The answer was cut off before it was finished, so it wasn\'t used. Ask for something shorter.');
    }

    private function noAnswer(): AiException
    {
        return AiException::because('The AI provider answered without any text. Try again.');
    }
}
