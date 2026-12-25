<?php

namespace App\Ai;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An AI request that gave nothing usable, with a sentence for the person who
 * asked. It is never logged, because the detail a provider sends back can
 * quote the text it was given.
 */
final class AiException extends RuntimeException implements ShouldntReport
{
    private function __construct(string $message, public readonly ?string $detail = null)
    {
        parent::__construct($message);
    }

    /**
     * $detail is the provider's own explanation. Only the page that sets up
     * the connection shows it.
     */
    public static function because(string $message, ?string $detail = null): self
    {
        return new self($message, $detail);
    }

    /**
     * Always a 422. Some hosts and proxies replace the body of a 502 or 504
     * with a page of their own, and the sentence would be lost.
     */
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
