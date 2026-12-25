<?php

namespace App\AiApps\Http;

use App\AiApps\Protocol\McpServer;
use App\AiApps\Protocol\Message;
use App\AiApps\Protocol\RpcError;
use App\AiApps\SiteAddress;
use App\AiApps\Tools\SiteTools;
use App\Api\ApiCaller;
use App\Api\ApiKeyRejected;
use App\Api\Http\IdentifyApiCaller;
use App\Api\Http\RefuseApiErrors;
use App\Api\Refusal;
use App\Sites\CurrentSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The address an AI app sends its messages to. One message, one answer in
 * JSON, and nothing is kept between two of them.
 *
 * It takes nothing without a key, not even the question which tools there
 * are, because the refusal is what makes an app offer to sign in.
 */
final class McpController
{
    public function __construct(
        private readonly CurrentSite $site,
        private readonly IdentifyApiCaller $identify,
        private readonly RefuseApiErrors $errors,
        private readonly McpServer $server,
    ) {}

    public function __invoke(Request $request): Response
    {
        $address = SiteAddress::of($request);

        // Taken off the request while the key is read.
        $sentKey = preg_match('/^\s*Bearer\b/i', (string) $request->headers->get('Authorization')) === 1;

        try {
            $caller = $this->caller($request);
        } catch (Refusal $e) {
            return $this->refuse($e->status, $e->body(), $e->headers, $address, $sentKey);
        } catch (ApiKeyRejected $e) {
            return $this->refuse($e->getStatusCode(), (array) $e->render()->getData(), $e->getHeaders(), $address, $sentKey);
        }

        $message = null;

        try {
            $message = Message::read($this->body($request));

            if ($message->isNotification()) {
                return new Response('', 202);
            }

            $tools = app()->make(SiteTools::class, ['caller' => $caller, 'address' => $address]);

            return $this->json(['jsonrpc' => '2.0', 'id' => $message->id, 'result' => $this->server->answer($message, $request->headers, $tools)]);
        } catch (Refusal $e) {
            return $this->refuse($e->status, $e->body(), $e->headers, $address, $sentKey);
        } catch (RpcError $e) {
            return $this->json($e->toArray($message?->id), $e->status);
        } catch (Throwable $e) {
            report($e);

            return $this->json((new RpcError(RpcError::INTERNAL, 'Something failed in StarSystem. The error log of the site says what.', 500))->toArray($message?->id), 500);
        }
    }

    /**
     * Whoever is asking, once everything about the request but its body is in
     * order.
     *
     * @throws Refusal
     * @throws ApiKeyRejected
     */
    private function caller(Request $request): ApiCaller
    {
        if (! SiteAddress::mayCarrySecrets($request)) {
            throw new Refusal('permission_denied', 403, 'This address only works over https.');
        }

        $origin = $request->headers->get('Origin');

        if ($origin !== null && ! SiteAddress::isOwn($origin, $request, $this->site->get())) {
            throw new Refusal('permission_denied', 403, 'A page on another website can\'t use this address.', '/header/Origin');
        }

        if (! $request->isMethod('POST')) {
            throw Refusal::method(['POST']);
        }

        $this->identify->handle($request, fn () => new Response);
        $caller = ApiCaller::of($request);

        return $caller->key === null ? throw Refusal::keyRequired() : $caller;
    }

    /**
     * @throws Refusal
     */
    private function body(Request $request): string
    {
        if (strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0])) !== 'application/json') {
            throw Refusal::contentType('application/json');
        }

        $body = (string) $request->getContent();
        $most = $this->errors->maxBytes();

        return strlen($body) > $most ? throw Refusal::tooLarge($most, null) : $body;
    }

    /**
     * @param  array<string, mixed>  $body  The refusal as the content API writes it.
     * @param  array<string, string|int|null>  $headers
     */
    private function refuse(int $status, array $body, array $headers, SiteAddress $address, bool $sentKey): JsonResponse
    {
        unset($headers['Cache-Control']);

        if ($status === 401) {
            // Where the app finds out how a person can let it in.
            $headers['WWW-Authenticate'] = 'Bearer '.($sentKey ? 'error="invalid_token", ' : '')
                .'resource_metadata="'.$address->metadata().'", scope="content"';
        }

        return $this->json((new RpcError(RpcError::REFUSED, (string) $body['message'], data: $body))->toArray(null), $status, $headers);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string|int|null>  $headers
     */
    private function json(array $body, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse($body, $status, $headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
