<?php

namespace App\AiApps;

use App\Models\Site;
use Illuminate\Http\Request;

/**
 * The addresses an AI app uses, on the domain the request came in on. An app
 * compares them with what a person typed, so they never name another domain
 * of the same site.
 */
final readonly class SiteAddress
{
    private function __construct(
        /** Such as `https://bakery.example`, which is also the name the site signs with as an issuer. */
        public string $root,
    ) {}

    public static function of(Request $request): self
    {
        return new self($request->root());
    }

    /**
     * Where the app sends its messages.
     */
    public function endpoint(): string
    {
        return "{$this->root}/api/mcp";
    }

    public function metadata(): string
    {
        return "{$this->root}/.well-known/oauth-protected-resource/api/mcp";
    }

    /**
     * An entry's page in the admin, where a person checks and publishes it.
     */
    public function review(int $modelId, int $entryId): string
    {
        return $this->root.route('admin.models.entries.edit', ['model' => $modelId, 'entry' => $entryId], false);
    }

    /**
     * Whether an app that asks for a key for $resource means this address.
     */
    public function is(string $resource): bool
    {
        return $resource === $this->endpoint() || $resource === $this->endpoint().'/';
    }

    /**
     * A secret may only travel encrypted. A developer's own computer is the
     * exception, since nothing leaves it.
     */
    public static function mayCarrySecrets(Request $request): bool
    {
        return $request->isSecure() || self::isLocal($request->getHost());
    }

    /**
     * Whether an Origin header names the address the request was sent to or
     * another domain of the site. A page anywhere else has no business here.
     */
    public static function isOwn(string $origin, Request $request, Site $site): bool
    {
        if ($origin === $request->getSchemeAndHttpHost()) {
            return true;
        }

        return in_array($origin, array_map(fn (string $domain) => "https://{$domain}", $site->domains), true);
    }

    public static function isLocal(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true) || str_ends_with($host, '.localhost');
    }
}
