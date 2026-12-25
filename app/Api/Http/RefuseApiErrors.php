<?php

namespace App\Api\Http;

use App\Api\Refusal;
use App\Files\UploadLimits;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Turns whatever fails while /api answers into the one refusal body, the
 * framework's own errors included. What the error says of itself is never
 * passed on, since it can hold a path or a query. It is in the log.
 */
final class RefuseApiErrors
{
    /** The largest JSON body, in bytes, where the host allows as much. */
    public const MOST_BYTES = 2 * 1024 * 1024;

    public function __construct(private readonly UploadLimits $limits) {}

    /**
     * Null for an error of any other address.
     */
    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        return $request->is('api', 'api/*') ? $this->refusal($e, $request)->toResponse($request) : null;
    }

    public function maxBytes(): int
    {
        return min(self::MOST_BYTES, $this->limits->toArray()['postMaxSize']);
    }

    private function refusal(Throwable $e, Request $request): Refusal
    {
        return match (true) {
            $e instanceof Refusal => $e,
            $e instanceof PostTooLargeException => Refusal::tooLarge(ApiBody::isMultipart($request) ? $this->limits->maxFileBytes() : $this->maxBytes()),
            // Another request holds the entry this one wants to write.
            $e instanceof LockTimeoutException => Refusal::unavailable(5),
            $e instanceof AuthenticationException => Refusal::keyRequired(),
            $e instanceof AuthorizationException => new Refusal('permission_denied', 403, 'This is not allowed.'),
            $e instanceof HttpExceptionInterface => $this->http($e),
            default => Refusal::serverError(),
        };
    }

    private function http(HttpExceptionInterface $e): Refusal
    {
        $headers = array_change_key_case($e->getHeaders());
        $after = is_numeric($headers['retry-after'] ?? null) ? (int) $headers['retry-after'] : 60;

        return match ($e->getStatusCode()) {
            401 => Refusal::keyRequired(),
            403 => new Refusal('permission_denied', 403, 'This is not allowed.'),
            404 => Refusal::addressNotFound(),
            405 => Refusal::method(array_values(array_filter(array_map('trim', explode(',', (string) ($headers['allow'] ?? '')))))),
            429 => Refusal::rateLimited($after),
            503 => Refusal::unavailable($after, 'The site is being updated. Try again shortly.'),
            default => $e->getStatusCode() < 500 ? Refusal::malformed('The request could not be read.', null) : Refusal::serverError(),
        };
    }
}
