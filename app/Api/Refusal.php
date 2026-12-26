<?php

namespace App\Api;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use stdClass;

/**
 * The content API says no. Every refusal has a code a program can compare, a
 * sentence for whoever builds that program, a pointer to the part of the
 * request that is wrong, and details that help with the code.
 *
 * The codes are a promise to apps already written, so one may be added and
 * none renamed. No message names anything hidden or anything of the server.
 */
final class Refusal extends RuntimeException implements Responsable, ShouldntReport
{
    /**
     * @param  string|null  $pointer  A JSON Pointer that starts with /body, /query, /path or /header.
     * @param  array<string, mixed>  $details
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly string $reason,
        public readonly int $status,
        string $message,
        public readonly ?string $pointer = null,
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function malformed(string $message, ?string $pointer = '/body'): self
    {
        return new self('request_malformed', 400, $message, $pointer);
    }

    public static function query(string $name, string $message): self
    {
        return new self('query_invalid', 400, $message, self::at('query', $name));
    }

    /**
     * @param  'unknown_field'|'not_filterable'|'not_ready'|'operator'|'value'|'too_many'  $because
     */
    public static function filter(string $because, string $message, string|int ...$path): self
    {
        return new self('filter_invalid', 400, $message, self::at('query', 'filter', ...$path), ['reason' => $because]);
    }

    /**
     * @param  'unknown_field'|'not_filterable'|'not_ready'  $because
     */
    public static function sort(string $because, string $message): self
    {
        return new self('sort_invalid', 400, $message, '/query/sort', ['reason' => $because]);
    }

    public static function cursor(): self
    {
        return new self('cursor_invalid', 400, 'This cursor is damaged or belongs to another list. Start again without one.', '/query/cursor');
    }

    public static function keyRequired(): self
    {
        return new self('key_required', 401, 'This needs an API key. Send one as "Authorization: Bearer ssk_...".', '/header/Authorization', headers: ['WWW-Authenticate' => 'Bearer']);
    }

    /**
     * For a preview code or token this site didn't make.
     */
    public static function previewInvalid(string $pointer): self
    {
        return new self('preview_invalid', 401, 'This preview is not one of this site. Press Preview in StarSystem again.', $pointer, headers: ['WWW-Authenticate' => 'Bearer']);
    }

    /**
     * For one that was used, is too old, or is no longer allowed.
     */
    public static function previewEnded(string $pointer): self
    {
        return new self('preview_ended', 401, 'This preview has ended. Press Preview in StarSystem again.', $pointer, headers: ['WWW-Authenticate' => 'Bearer']);
    }

    /**
     * @param  string  $permission  The word the model's description uses for it, or see_files, upload_files or edit_files.
     */
    public static function permission(string $permission, string $message, ?string $pointer = null): self
    {
        return new self('permission_denied', 403, $message, $pointer, ['permission' => $permission]);
    }

    public static function addressNotFound(): self
    {
        return new self('address_not_found', 404, 'There is no such address in this version of the API.');
    }

    public static function modelNotFound(): self
    {
        return new self('model_not_found', 404, 'There is no such model.', '/path/model');
    }

    public static function entryNotFound(): self
    {
        return new self('entry_not_found', 404, 'There is no such entry.', '/path/id');
    }

    public static function fileNotFound(): self
    {
        return new self('file_not_found', 404, 'There is no such file.', '/path/id');
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function method(array $allowed): self
    {
        return new self('method_not_allowed', 405, 'This address takes '.implode(', ', $allowed).'.', details: ['allowed' => $allowed], headers: ['Allow' => implode(', ', $allowed)]);
    }

    /**
     * @param  int|null  $stored  The stored version, or null when the caller can't see the entry.
     */
    public static function versionConflict(?int $stored): self
    {
        return new self('version_conflict', 409, 'Somebody changed this entry first. Read it again and decide what to keep.', '/body/version', $stored === null ? [] : ['version' => $stored]);
    }

    public static function entryInTrash(): self
    {
        return new self('entry_in_trash', 409, 'This entry is in the trash. Restore it before changing it.', '/path/id');
    }

    public static function entryNotInTrash(): self
    {
        return new self('entry_not_in_trash', 409, 'Only an entry in the trash can be deleted for good. Move it there first.', '/path/id');
    }

    public static function repeatMismatch(): self
    {
        return new self('repeat_mismatch', 409, 'This Idempotency-Key was used for a different request. Send a new one.', '/header/Idempotency-Key');
    }

    public static function repeatInProgress(int $retryAfter): self
    {
        return new self('repeat_in_progress', 409, "The first request with this Idempotency-Key isn't finished yet. Try again shortly.", '/header/Idempotency-Key', headers: ['Retry-After' => (string) $retryAfter]);
    }

    public static function tooLarge(int $maxBytes, ?string $pointer = '/body'): self
    {
        return new self('request_too_large', 413, "This is larger than the {$maxBytes} bytes this site accepts.", $pointer, ['max_bytes' => $maxBytes]);
    }

    public static function contentType(string $expected): self
    {
        return new self('content_type_unsupported', 415, "The body has to be sent as {$expected}.", '/header/Content-Type', ['expected' => $expected]);
    }

    /**
     * @param  non-empty-list<array{pointer: string, message: string}>  $errors
     */
    public static function validation(array $errors): self
    {
        return new self('validation_failed', 422, $errors[0]['message'], $errors[0]['pointer'], ['errors' => $errors]);
    }

    public static function file(string $message): self
    {
        return new self('file_refused', 422, $message, '/body/file');
    }

    public static function rateLimited(int $retryAfter): self
    {
        return new self('rate_limited', 429, "Too many requests. Try again in {$retryAfter} seconds.", details: ['retry_after' => $retryAfter], headers: ['Retry-After' => (string) $retryAfter]);
    }

    public static function serverError(): self
    {
        return new self('server_error', 500, 'Something failed in StarSystem. The error log of the site says what.');
    }

    public static function unavailable(int $retryAfter, string $message = "The site can't answer this right now. Try again shortly."): self
    {
        return new self('temporarily_unavailable', 503, $message, details: ['retry_after' => $retryAfter], headers: ['Retry-After' => (string) $retryAfter]);
    }

    /**
     * A JSON Pointer from its parts, with the two characters it reserves
     * escaped.
     */
    public static function at(string|int ...$parts): string
    {
        return implode('', array_map(fn ($part) => '/'.strtr((string) $part, ['~' => '~0', '/' => '~1']), $parts));
    }

    /**
     * @return array{code: string, message: string, pointer: string|null, details: array<string, mixed>|stdClass}
     */
    public function body(): array
    {
        return [
            'code' => $this->reason,
            'message' => $this->getMessage(),
            'pointer' => $this->pointer,
            'details' => $this->details === [] ? new stdClass : $this->details,
        ];
    }

    public function toResponse($request): JsonResponse
    {
        return new JsonResponse($this->body(), $this->status, $this->headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
