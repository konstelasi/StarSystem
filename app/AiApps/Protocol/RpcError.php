<?php

namespace App\AiApps\Protocol;

use RuntimeException;

/**
 * An error of the protocol itself, answered in the `error` member of a
 * message. A tool that can't do what it was asked answers a result that says
 * so instead, because the app's language model only reads those.
 */
final class RpcError extends RuntimeException
{
    public const PARSE = -32700;

    public const INVALID_REQUEST = -32600;

    public const METHOD_NOT_FOUND = -32601;

    public const INVALID_PARAMS = -32602;

    public const INTERNAL = -32603;

    /** Refused before a method ran. The data holds the refusal. */
    public const REFUSED = -32001;

    public const HEADER_MISMATCH = -32020;

    public const UNSUPPORTED_VERSION = -32022;

    /**
     * @param  array<string, mixed>|null  $data
     */
    public function __construct(
        public readonly int $rpcCode,
        string $message,
        public readonly int $status = 400,
        public readonly ?array $data = null,
    ) {
        parent::__construct($message);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(string|int|null $id): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $this->rpcCode,
                'message' => $this->getMessage(),
                ...($this->data === null ? [] : ['data' => $this->data]),
            ],
        ];
    }
}
