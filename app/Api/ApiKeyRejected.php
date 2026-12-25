<?php

namespace App\Api;

use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The request carried a key that doesn't work. It is never treated as a
 * request without a key, so a program with a dead key hears about it instead
 * of quietly getting less.
 *
 * Why a key stopped is told only to a caller that sent the right secret.
 */
final class ApiKeyRejected extends HttpException
{
    /**
     * @param  array<string, string|int>  $details
     * @param  array<string, string|int>  $headers
     */
    private function __construct(
        public readonly string $reason,
        string $message,
        public readonly array $details = [],
        int $status = 401,
        array $headers = ['WWW-Authenticate' => 'Bearer'],
    ) {
        parent::__construct($status, $message, headers: [...$headers, 'Cache-Control' => 'no-store']);
    }

    public static function invalid(): self
    {
        return new self('key_invalid', 'This API key is not valid for this site.');
    }

    public static function revoked(): self
    {
        return new self('key_revoked', 'This API key has been revoked.');
    }

    public static function expired(CarbonInterface $at): self
    {
        return new self('key_expired', 'This API key has expired.', ['expired_at' => $at->toImmutable()->utc()->format('Y-m-d\TH:i:s\Z')]);
    }

    /**
     * Rotated, and the time both secrets worked is over.
     */
    public static function replaced(): self
    {
        return new self('key_revoked', 'This API key has a new secret, and this one no longer works.');
    }

    public static function tooManyAttempts(int $seconds): self
    {
        return new self('rate_limited', 'Too many failed attempts. Try again in a minute.', ['retry_after' => $seconds], 429, ['Retry-After' => $seconds]);
    }

    /**
     * The body every refusal of the content API has.
     */
    public function render(): JsonResponse
    {
        return new JsonResponse([
            'code' => $this->reason,
            'message' => $this->getMessage(),
            'pointer' => $this->getStatusCode() === 401 ? '/header/Authorization' : null,
            'details' => (object) $this->details,
        ], $this->getStatusCode(), $this->getHeaders());
    }
}
