<?php

namespace App\AiApps\Protocol;

use stdClass;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * The versions of the Model Context Protocol the site speaks, and which one a
 * request uses. A newer app names it in every message. An older one agrees on
 * it once with `initialize` and names it in a header from then on.
 */
final class ProtocolVersion
{
    public const NEWEST = '2026-07-28';

    /** The one an older app is offered when it asks for one we don't speak. */
    public const NEWEST_WITH_HANDSHAKE = '2025-11-25';

    /** @var list<string> */
    public const ALL = [self::NEWEST, self::NEWEST_WITH_HANDSHAKE, '2025-06-18'];

    /**
     * @throws RpcError when the site doesn't speak it, or headers and body disagree
     */
    public static function of(Message $message, HeaderBag $headers): string
    {
        $inBody = $message->meta('protocolVersion');
        $inHeader = $headers->get('MCP-Protocol-Version');

        if ($inBody === null) {
            return self::withHandshake($message, $inHeader);
        }

        if ($inBody !== $inHeader) {
            throw self::mismatch('MCP-Protocol-Version', $inHeader);
        }

        if (! in_array($inBody, self::ALL, true)) {
            throw self::unsupported($inBody);
        }

        if ($inBody !== self::NEWEST) {
            return $inBody;
        }

        // Machines between the app and the site may have acted on the headers
        // alone, so they have to say what the body says.
        self::compare('Mcp-Method', $headers->get('Mcp-Method'), $message->method);

        if ($message->method === 'tools/call') {
            self::compare('Mcp-Name', self::decode($headers->get('Mcp-Name')), $message->params->name ?? null);
        }

        if (! $message->meta('clientCapabilities') instanceof stdClass) {
            throw new RpcError(RpcError::INVALID_PARAMS, 'The _meta of the params has no io.modelcontextprotocol/clientCapabilities.');
        }

        return $inBody;
    }

    /**
     * The version `initialize` answers with, which is the one asked for when
     * the site speaks it and it still has a handshake.
     */
    public static function agree(mixed $asked): string
    {
        return is_string($asked) && $asked !== self::NEWEST && in_array($asked, self::ALL, true) ? $asked : self::NEWEST_WITH_HANDSHAKE;
    }

    private static function withHandshake(Message $message, ?string $inHeader): string
    {
        // This message is what settles the version, whatever the header says.
        if ($message->method === 'initialize') {
            return self::agree($message->params->protocolVersion ?? null);
        }

        $version = $inHeader ?? self::NEWEST_WITH_HANDSHAKE;

        if (! in_array($version, self::ALL, true)) {
            throw self::unsupported($version);
        }

        if ($version === self::NEWEST) {
            throw new RpcError(RpcError::HEADER_MISMATCH, 'Header mismatch: MCP-Protocol-Version names a version that the _meta of the params has to name too.');
        }

        return $version;
    }

    private static function compare(string $header, ?string $sent, mixed $inBody): void
    {
        if ($sent === null || $sent !== $inBody) {
            throw self::mismatch($header, $sent);
        }
    }

    /**
     * A value that a header can't carry as it is arrives in base64.
     */
    private static function decode(?string $value): ?string
    {
        if ($value === null || preg_match('/^=\?base64\?(.*)\?=$/D', $value, $parts) !== 1) {
            return $value;
        }

        $decoded = base64_decode($parts[1], true);

        return $decoded === false ? null : $decoded;
    }

    private static function mismatch(string $header, ?string $sent): RpcError
    {
        return new RpcError(RpcError::HEADER_MISMATCH, $sent === null
            ? "Header mismatch: {$header} is missing or can't be read."
            : "Header mismatch: {$header} doesn't match the body.");
    }

    private static function unsupported(mixed $asked): RpcError
    {
        return new RpcError(RpcError::UNSUPPORTED_VERSION, 'Unsupported protocol version', data: [
            'supported' => self::ALL,
            'requested' => is_string($asked) ? mb_substr($asked, 0, 50) : null,
        ]);
    }
}
