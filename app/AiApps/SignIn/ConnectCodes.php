<?php

namespace App\AiApps\SignIn;

use App\AiApps\ConnectedApps;
use App\AiApps\SiteAddress;
use App\Models\AiAppCode;
use App\Models\ApiKey;
use App\Models\ApiKeySecret;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * The one-time codes that stand between a person pressing "Connect" and the
 * app holding a secret. The code travels through a browser, so it is worth
 * nothing without the text the app made up at the start and kept to itself.
 */
final class ConnectCodes
{
    private const MINUTES = 2;

    /** How long a code is kept after its end, to notice a second use. */
    private const KEEP_DAYS = 1;

    public function __construct(private readonly ConnectedApps $apps) {}

    /**
     * No key is made yet, so an attempt that breaks off leaves none behind.
     */
    public function issue(User $person, ConnectRequest $request, Choice $choice): string
    {
        $code = Str::random(48);

        AiAppCode::create([
            'code_hash' => $this->hash($code),
            'user_id' => $person->id,
            'app_id' => $request->clientId,
            'app_name' => $request->appName,
            'redirect_uri' => $request->redirectUri,
            'resource' => $request->resource,
            'challenge' => $request->challenge,
            'permissions' => ['files' => $choice->files, 'models' => $choice->models, 'tools' => $choice->tools],
            'key_name' => $choice->name,
            'key_expires_at' => $choice->expiresAt,
            'renews_key_id' => $choice->renews,
            'expires_at' => CarbonImmutable::now()->addMinutes(self::MINUTES),
        ]);

        return $code;
    }

    /**
     * Trades a code for the secret of a key.
     *
     * @param  array<array-key, mixed>  $sent
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string}
     *
     * @throws OAuthError
     */
    public function trade(#[SensitiveParameter] array $sent, SiteAddress $site): array
    {
        if (($sent['grant_type'] ?? null) !== 'authorization_code') {
            throw isset($sent['grant_type'])
                ? new OAuthError('unsupported_grant_type', 'Only grant_type=authorization_code is supported. After a key expires the person signs in again.')
                : new OAuthError('invalid_request', 'The grant_type is missing.');
        }

        foreach (['code', 'client_id', 'redirect_uri', 'code_verifier'] as $name) {
            if (! is_string($sent[$name] ?? null) || $sent[$name] === '') {
                throw new OAuthError('invalid_request', "The {$name} is missing.");
            }
        }

        if (! ClientDocument::isClientId($sent['client_id'])) {
            throw new OAuthError('invalid_client', 'The client_id is not an address the site accepts.');
        }

        $resource = $sent['resource'] ?? null;

        if ($resource !== null && (! is_string($resource) || ! $site->is($resource))) {
            throw new OAuthError('invalid_target', 'The resource has to be '.$site->endpoint().'.');
        }

        // Nothing is thrown inside, because that would undo the stopping of
        // a secret whose code turned up twice.
        $made = DB::transaction(fn () => $this->use($sent, $site));

        if ($made === null) {
            throw new OAuthError('invalid_grant', 'This code was already used, is too old, or was not made for this app. Start again.');
        }

        return [
            'access_token' => $made['token'],
            'token_type' => 'Bearer',
            'expires_in' => max(0, (int) CarbonImmutable::now()->diffInSeconds($made['key']->expires_at)),
            'scope' => 'content',
        ];
    }

    /**
     * Forgets codes that ended more than a day ago, on every site.
     */
    public function prune(): int
    {
        return AiAppCode::withoutGlobalScopes()->where('expires_at', '<', CarbonImmutable::now()->subDays(self::KEEP_DAYS))->toBase()->delete();
    }

    /**
     * @param  array<array-key, mixed>  $sent
     * @return array{key: ApiKey, token: string}|null
     */
    private function use(#[SensitiveParameter] array $sent, SiteAddress $site): ?array
    {
        // Held until this is done, so of two requests with one code the
        // second sees that it was used.
        $code = AiAppCode::query()->with('person')->where('code_hash', $this->hash($sent['code']))->lockForUpdate()->first();

        if ($code === null || ! $this->isTheSameApp($code, $sent, $site)) {
            return null;
        }

        if ($code->used_at !== null) {
            // Whoever came first may not have been the app, so neither keeps
            // a working secret.
            ApiKeySecret::query()->whereKey($code->secret_id)->update(['expires_at' => CarbonImmutable::now()]);

            return null;
        }

        if ($code->expires_at->isPast() || $code->person === null) {
            return null;
        }

        $code->update(['used_at' => CarbonImmutable::now()]);

        $made = $this->apps->connect($code->person, $code->app_id, $code->app_name, new Choice(
            $code->key_name,
            $code->permissions['files'],
            $code->permissions['models'],
            $code->key_expires_at,
            $code->renews_key_id,
            // A code from before an update has none.
            $code->permissions['tools'] ?? [],
        ));

        if ($made !== null) {
            $code->update(['secret_id' => $made['key']->secrets()->value('id')]);
        }

        return $made;
    }

    /**
     * @param  array<array-key, mixed>  $sent
     */
    private function isTheSameApp(AiAppCode $code, #[SensitiveParameter] array $sent, SiteAddress $site): bool
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $sent['code_verifier'], true)), '+/', '-_'), '=');

        return hash_equals($code->challenge, $challenge)
            && $code->app_id === $sent['client_id']
            && $code->redirect_uri === $sent['redirect_uri']
            && $site->is($code->resource);
    }

    private function hash(#[SensitiveParameter] string $code): string
    {
        return hash('sha256', $code);
    }
}
