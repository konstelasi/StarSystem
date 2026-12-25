<?php

namespace App\AiApps\SignIn;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A code was not traded. The body has the form OAuth sets, which an app's
 * sign-in code reads.
 */
final class OAuthError extends RuntimeException implements ShouldntReport
{
    /**
     * @param  'invalid_request'|'invalid_client'|'invalid_grant'|'invalid_target'|'unsupported_grant_type'|'slow_down'  $error
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly string $error,
        string $description,
        public readonly int $status = 400,
        private readonly array $headers = [],
    ) {
        parent::__construct($description);
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(
            ['error' => $this->error, 'error_description' => $this->getMessage()],
            $this->status,
            ['Cache-Control' => 'no-store', ...$this->headers],
        );
    }
}
