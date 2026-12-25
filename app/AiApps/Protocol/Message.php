<?php

namespace App\AiApps\Protocol;

use JsonException;
use stdClass;

/**
 * One message an AI app sent. Without an id it is a notification, which gets
 * no answer.
 *
 * Objects stay objects here, so a list sent where an object belongs is seen.
 */
final readonly class Message
{
    private function __construct(
        public string|int|null $id,
        public string $method,
        public stdClass $params,
    ) {}

    /**
     * @throws RpcError when the body is not one well-formed message
     */
    public static function read(string $body): self
    {
        try {
            $sent = json_decode($body, flags: JSON_THROW_ON_ERROR, depth: 64);
        } catch (JsonException) {
            throw new RpcError(RpcError::PARSE, 'The body is not valid JSON.');
        }

        if (is_array($sent)) {
            throw new RpcError(RpcError::INVALID_REQUEST, 'Send one message in each request.');
        }

        if (! $sent instanceof stdClass || ($sent->jsonrpc ?? null) !== '2.0' || ! is_string($sent->method ?? null) || $sent->method === '') {
            throw new RpcError(RpcError::INVALID_REQUEST, 'The body is not a JSON-RPC 2.0 request.');
        }

        $id = null;

        if (property_exists($sent, 'id')) {
            if (! is_string($sent->id) && ! is_int($sent->id)) {
                throw new RpcError(RpcError::INVALID_REQUEST, 'The id has to be a text or a whole number.');
            }

            $id = $sent->id;
        }

        $params = $sent->params ?? new stdClass;

        if (! $params instanceof stdClass) {
            throw new RpcError(RpcError::INVALID_REQUEST, 'The params have to be an object.');
        }

        return new self($id, $sent->method, $params);
    }

    public function isNotification(): bool
    {
        return $this->id === null;
    }

    /**
     * A value from the request's `_meta`, where a newer app puts what an
     * older one sent once at the start.
     */
    public function meta(string $name): mixed
    {
        $meta = $this->params->_meta ?? null;

        return $meta instanceof stdClass ? ($meta->{"io.modelcontextprotocol/{$name}"} ?? null) : null;
    }
}
