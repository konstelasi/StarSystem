<?php

namespace App\Preview;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Api\Refusal;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * The preview code a browser carries to an outside website, and the preview
 * token that website trades it for. Both are signed texts that say which site,
 * model, entry and person they are for and when they end, so nothing is stored
 * for them. Only a code that was used is remembered, by its hash, until it
 * would have ended anyway.
 *
 * The signature also covers the preview address, so changing or removing the
 * address ends every code and token given out before.
 */
final class PreviewPasses
{
    public const CODE_SECONDS = 120;

    public const TOKEN_SECONDS = 3600;

    /** The kind and the prefix of each. The kind is signed, so one never passes as the other. */
    private const CODE = ['code', 'spc_'];

    private const TOKEN = ['token', 'spt_'];

    private const LONGEST = 300;

    private const INVALID_CODE = '/body/preview_code';

    private const INVALID_TOKEN = '/header/X-StarSystem-Preview';

    public function __construct(
        private readonly PreviewAddress $address,
        private readonly CurrentSite $site,
        private readonly PublicAccess $public,
        private readonly SiteAccess $access,
        private readonly Repository $cache,
    ) {}

    public function code(User $user, int $modelId, int $entryId): string
    {
        $expires = now()->getTimestamp() + self::CODE_SECONDS;

        // The random part keeps two presses in the same second apart, or the
        // second code would count as used.
        return $this->write(self::CODE, "{$this->site->tenantId()}.{$modelId}.{$entryId}.{$user->id}.{$expires}.".Str::random(16));
    }

    /**
     * The token for a code, which works once.
     *
     * @return array{token: string, expires_at: CarbonImmutable, entry: PreviewedEntry}
     *
     * @throws Refusal
     */
    public function trade(#[SensitiveParameter] string $code): array
    {
        [$modelId, $entryId, $userId] = $this->check(self::CODE, $code, self::INVALID_CODE);

        // Asked last, so a refused code is not used up. add() writes only when
        // nothing is there, so of two requests at once one gets false.
        if (! $this->cache->add('preview-code:'.hash('sha256', $code), 1, self::CODE_SECONDS)) {
            throw Refusal::previewEnded(self::INVALID_CODE);
        }

        $expires = now()->getTimestamp() + self::TOKEN_SECONDS;

        return [
            'token' => $this->write(self::TOKEN, "{$this->site->tenantId()}.{$modelId}.{$entryId}.{$userId}.{$expires}"),
            'expires_at' => CarbonImmutable::createFromTimestampUTC($expires),
            'entry' => new PreviewedEntry($modelId, $entryId),
        ];
    }

    /**
     * @throws Refusal
     */
    public function read(#[SensitiveParameter] string $token): PreviewedEntry
    {
        [$modelId, $entryId] = $this->check(self::TOKEN, $token, self::INVALID_TOKEN);

        return new PreviewedEntry($modelId, $entryId);
    }

    /**
     * @param  array{string, string}  $kind
     */
    private function write(array $kind, string $payload): string
    {
        return "{$kind[1]}{$payload}.{$this->signature($kind[0], $payload, (string) $this->address->get())}";
    }

    /**
     * The model, entry and person of a code or token of this site that still
     * holds.
     *
     * @param  array{string, string}  $kind
     * @return array{int, int, int}
     *
     * @throws Refusal preview_invalid when this site didn't make it, and preview_ended when it no longer holds
     */
    private function check(array $kind, #[SensitiveParameter] string $pass, string $pointer): array
    {
        $number = '([1-9][0-9]{0,18})';
        $random = $kind === self::CODE ? '\.[A-Za-z0-9]{16}' : '';
        $form = "/^{$kind[1]}({$number}\.{$number}\.{$number}\.{$number}\.{$number}{$random})\.([A-Za-z0-9_-]{43})$/D";
        $address = $this->address->get();

        if (strlen($pass) > self::LONGEST
            || preg_match($form, $pass, $parts) !== 1
            || $address === null
            || ! hash_equals($this->signature($kind[0], $parts[1], $address), $parts[7])
            || (int) $parts[2] !== $this->site->tenantId()) {
            throw Refusal::previewInvalid($pointer);
        }

        [$modelId, $entryId, $userId, $expires] = [(int) $parts[3], (int) $parts[4], (int) $parts[5], (int) $parts[6]];

        // One answer for all of these, so it tells nothing about the person.
        if (now()->getTimestamp() >= $expires || ! $this->stillAllowed($userId, $modelId)) {
            throw Refusal::previewEnded($pointer);
        }

        return [$modelId, $entryId, $userId];
    }

    private function stillAllowed(int $userId, int $modelId): bool
    {
        $user = User::query()->find($userId);

        return $user !== null
            && ! $user->is_api_key
            && $this->access->allows($user, Ability::ENTRIES_VIEW, $modelId)
            && $this->public->forModel($modelId) !== null;
    }

    private function signature(string $kind, string $payload, string $address): string
    {
        $signed = "starsystem-preview\n{$kind}\n{$payload}\n{$address}\n{$this->address->mark()}";

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $signed, config()->string('app.key'), true)), '+/', '-_'), '=');
    }
}
