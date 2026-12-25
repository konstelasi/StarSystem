<?php

namespace App\Api\Http;

use Illuminate\Http\JsonResponse;

/**
 * An answer of the content API, written the way the contract shows it.
 */
final class ApiAnswer extends JsonResponse
{
    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public function __construct(array $body, int $status = 200, array $headers = [])
    {
        // Text that isn't UTF-8, from an import for one, must not lose the
        // whole answer.
        parent::__construct($body, $status, $headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
