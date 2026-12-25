<?php

namespace App\AiApps\Http;

use App\AiApps\SiteAddress;
use App\Http\Controllers\Controller;
use App\Sites\CurrentSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The two documents an AI app reads to learn where to sign in. They hold
 * nothing that isn't public.
 */
class PublicDocumentsController extends Controller
{
    /** The one permission name there is. What an app may really do is its key's. */
    private const SCOPES = ['content'];

    public function resource(Request $request, CurrentSite $site): JsonResponse
    {
        $address = SiteAddress::of($request);

        return $this->document([
            'resource' => $address->endpoint(),
            'authorization_servers' => [$address->root],
            'scopes_supported' => self::SCOPES,
            'bearer_methods_supported' => ['header'],
            'resource_name' => $site->get()->name,
        ]);
    }

    public function server(Request $request): JsonResponse
    {
        $address = SiteAddress::of($request);

        return $this->document([
            'issuer' => $address->root,
            'authorization_endpoint' => "{$address->root}/admin/connect",
            'token_endpoint' => "{$address->endpoint()}/token",
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
            'scopes_supported' => self::SCOPES,
        ]);
    }

    /**
     * Never kept by a cache, which could go on giving it out after AI apps
     * were switched off.
     *
     * @param  array<string, mixed>  $body
     */
    private function document(array $body): JsonResponse
    {
        return new JsonResponse($body, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
