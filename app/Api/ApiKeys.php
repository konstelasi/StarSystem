<?php

namespace App\Api;

use App\Access\KeyAbility;
use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\AiApps\Tools\KeyTools;
use App\Models\ApiKey;
use App\Models\ApiKeySecret;
use App\Models\Role;
use App\Models\User;
use App\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * The current site's API keys: making, changing, rotating and revoking them,
 * and telling which one a request carries.
 *
 * What a program sends is `ssk_` and 55 letters and digits. The first 12 are a
 * public id, which finds the row and is no secret. The other 43 are the
 * secret, 256 random bits, returned once by create() and rotate(). Only its
 * sha256 is stored, with its last four characters to tell secrets apart. A
 * slow hash would add nothing to a value nobody can guess.
 *
 * A key stands on its own, so it keeps working when the person who made it
 * leaves or loses an ability. That person may still know the secret, so
 * knownTo() names the working keys someone made or was shown, for the pages
 * that pause or remove them.
 */
class ApiKeys
{
    /** Failed attempts allowed per minute. */
    public const ATTEMPTS = 20;

    /** How often a key's last use is written, in minutes. */
    private const USED_EVERY = 5;

    private const ID_LENGTH = 12;

    private const SECRET_LENGTH = 43;

    public function __construct(
        private readonly CurrentSite $site,
        private readonly SiteAccess $access,
        private readonly ActivityLog $activity,
        private readonly KeyTools $tools,
    ) {}

    /**
     * Makes a key. Whether $actor may give these permissions is for the
     * caller to ask first, with exceeds().
     *
     * @param  list<string>  $files  Permissions for the site's files.
     * @param  array<int, list<string>>  $models  Permissions on entries, by model id.
     * @param  array<array-key, string>  $tools  Tools of modules, as KeyTools::sync() takes them.
     * @return array{key: ApiKey, token: string}
     */
    public function create(User $actor, string $name, array $files, array $models, ?CarbonImmutable $expiresAt = null, array $tools = []): array
    {
        $allowed = [];

        [$key, $token] = DB::transaction(function () use ($actor, $name, $files, $models, $expiresAt, $tools, &$allowed) {
            $handle = 'api-key-'.Str::lower((string) Str::ulid());

            // No address that could receive mail, and a password nobody knows.
            // Sign-in looks for people only, so neither is ever asked for.
            $account = new User(['name' => $name, 'email' => "{$handle}@keys.invalid", 'password' => Str::random(64)]);
            $account->forceFill(['is_api_key' => true])->save();

            $role = new Role(['tenant_id' => $this->site->tenantId(), 'name' => $handle, 'system' => false]);
            $role->forceFill(['is_api_key' => true])->save();
            $role->syncAbilities($files);
            $role->syncModelAbilities($models);

            $key = ApiKey::create([
                'user_id' => $account->id,
                'role_id' => $role->id,
                'name' => $name,
                'created_by' => $actor->id,
                'expires_at' => $expiresAt,
            ]);

            $allowed = $this->tools->sync($key, $tools)['added'];

            return [$key, $this->issue($key, $actor)];
        });

        $this->activity->record(ActivityAction::KEY_CREATED, $key, array_filter([
            'abilities' => $files,
            'tools_added' => $allowed,
            'models' => Role::modelChanges([], $models),
            'expires' => $expiresAt?->format('Y-m-d'),
        ]), $actor);

        return ['key' => $key, 'token' => $token];
    }

    /**
     * @param  list<string>  $files
     * @param  array<int, list<string>>  $models
     * @param  array<array-key, string>|null  $tools  Tools of modules, or null to leave them as they are.
     */
    public function update(ApiKey $key, User $actor, string $name, array $files, array $models, ?CarbonImmutable $expiresAt = null, ?array $tools = null): void
    {
        $oldName = $key->name;
        $oldExpiry = $key->expires_at?->format('Y-m-d');
        $filesBefore = $key->role->abilities();
        $modelsBefore = $key->role->modelAbilities();

        $tooled = ['added' => [], 'removed' => []];

        DB::transaction(function () use ($key, $name, $files, $models, $expiresAt, $tools, &$tooled) {
            $key->update(['name' => $name, 'expires_at' => $expiresAt]);
            // The author's name on what the key wrote.
            $key->account->update(['name' => $name]);
            $key->role->syncAbilities($files);
            $key->role->syncModelAbilities($models);

            if ($tools !== null) {
                $tooled = $this->tools->sync($key, $tools);
            }
        });

        $this->access->forget();

        $expiry = $expiresAt?->format('Y-m-d');

        $changes = array_filter([
            'renamed_from' => $oldName !== $name ? $oldName : null,
            'added' => array_values(array_diff($files, $filesBefore)),
            'removed' => array_values(array_diff($filesBefore, $files)),
            'models' => Role::modelChanges($modelsBefore, $models),
            'tools_added' => $tooled['added'],
            'tools_removed' => $tooled['removed'],
            'expires' => $expiry !== $oldExpiry ? ($expiry ?? 'never') : null,
        ]);

        if ($changes !== []) {
            $this->activity->record(ActivityAction::KEY_UPDATED, $key, $changes, $actor);
        }
    }

    /**
     * Gives the key a new secret, shown to $actor. The one it has now stops
     * after $overlapMinutes, or at once when that is 0. One left over from an
     * earlier rotation stops at once, so there are never more than two.
     */
    public function rotate(ApiKey $key, User $actor, int $overlapMinutes = 0): string
    {
        $token = DB::transaction(function () use ($key, $actor, $overlapMinutes) {
            // Two rotations at once would each leave the other's secret alive.
            ApiKey::query()->whereKey($key->id)->lockForUpdate()->firstOrFail();

            ApiKeySecret::query()->where('api_key_id', $key->id)->where('expires_at', '>', now())->update(['expires_at' => now()]);
            ApiKeySecret::query()->where('api_key_id', $key->id)->whereNull('expires_at')->update(['expires_at' => now()->addMinutes($overlapMinutes)]);

            return $this->issue($key, $actor);
        });

        $this->activity->record(ActivityAction::KEY_ROTATED, $key, ['overlap_minutes' => $overlapMinutes], $actor);

        return $token;
    }

    /**
     * Stops the key for good, from the next request on.
     */
    public function revoke(ApiKey $key, User $actor): void
    {
        if ($key->isRevoked()) {
            return;
        }

        $key->update(['revoked_at' => now()]);
        $this->access->forget();

        $this->activity->record(ActivityAction::KEY_REVOKED, $key, [], $actor);
    }

    /**
     * The key a request carries.
     *
     * @throws ApiKeyRejected when it is no working key of the current site
     */
    public function authenticate(#[SensitiveParameter] string $token, string $ip): ApiKey
    {
        [$publicId, $secret] = $this->parse($token);

        $row = $publicId === null ? null : ApiKeySecret::query()->with(['key.role', 'key.account'])->where('public_id', $publicId)->first();
        // Null for a key of another site as well, which reads as unknown.
        $key = $row?->key;

        // Failures on a known key are counted for that key, so one program with
        // an old secret doesn't lock out the others behind the same address.
        $counter = "api-key:{$ip}".($key === null ? '' : ":{$row->public_id}");

        if (RateLimiter::tooManyAttempts($counter, self::ATTEMPTS)) {
            throw ApiKeyRejected::tooManyAttempts(RateLimiter::availableIn($counter));
        }

        if ($key === null || ! hash_equals($row->hash, $this->hash($secret))) {
            RateLimiter::hit($counter);

            throw ApiKeyRejected::invalid();
        }

        match (true) {
            $key->isRevoked() => throw ApiKeyRejected::revoked(),
            $key->isExpired() => throw ApiKeyRejected::expired($key->expires_at),
            ! $row->isLive() => throw ApiKeyRejected::replaced(),
            default => null,
        };

        $this->noteUsed($row);

        return $key;
    }

    /**
     * What the person may give a key, for one model or, without one, for the
     * site's files.
     *
     * @return list<string>
     */
    public function givable(User $actor, ?int $modelId = null): array
    {
        return array_values(array_intersect(
            KeyAbility::givenBy($this->access->effective($actor, $modelId)),
            array_keys($modelId === null ? KeyAbility::files() : KeyAbility::entries()),
        ));
    }

    /**
     * Whether these permissions go beyond what the person holds, so that a
     * key with them would do for them what they can't do themselves.
     *
     * @param  list<string>  $files
     * @param  array<int, list<string>>  $models
     * @param  array<array-key, string>  $tools
     */
    public function exceeds(User $actor, array $files, array $models, array $tools = []): bool
    {
        if (array_diff($files, $this->givable($actor)) !== [] || $this->tools->refused($actor, $tools)) {
            return true;
        }

        foreach ($models as $modelId => $abilities) {
            if (array_diff($abilities, $this->givable($actor, $modelId)) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the person may change or rotate this key. Both hand them the
     * power it has, so they must hold all of it. Revoking only takes away and
     * doesn't ask this.
     */
    public function mayChange(User $actor, ApiKey $key): bool
    {
        return ! $key->isRevoked()
            && ! $this->exceeds($actor, $key->role->abilities(), $key->role->modelAbilities())
            && $this->tools->heldBy($actor, $key);
    }

    /**
     * This site's working keys that one of these people made, or was shown a
     * secret of that still works.
     *
     * @param  list<int>  $userIds
     * @return Collection<int, ApiKey>
     */
    public function knownTo(array $userIds): Collection
    {
        return ApiKey::query()
            ->working()
            ->where(fn (Builder $query) => $query
                ->whereIn('created_by', $userIds)
                ->orWhereHas('secrets', fn (Builder $secrets) => $secrets
                    ->whereIn('issued_to', $userIds)
                    ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))))
            ->orderBy('name')
            ->get();
    }

    /**
     * The same, by the id of each person who knows any.
     *
     * @param  list<int>  $userIds
     * @return array<int, list<ApiKey>>
     */
    public function knownByPerson(array $userIds): array
    {
        $known = [];

        foreach ($this->knownTo($userIds)->load('secrets') as $key) {
            $people = $key->secrets->filter(fn (ApiKeySecret $secret) => $secret->isLive())->pluck('issued_to')->push($key->created_by);

            foreach (array_intersect($userIds, $people->all()) as $id) {
                $known[$id][] = $key;
            }
        }

        return $known;
    }

    private function issue(ApiKey $key, User $actor): string
    {
        $publicId = Str::random(self::ID_LENGTH);
        $secret = Str::random(self::SECRET_LENGTH);

        $key->secrets()->create([
            'public_id' => $publicId,
            'hash' => $this->hash($secret),
            'last_four' => substr($secret, -4),
            'issued_to' => $actor->id,
        ]);

        return "ssk_{$publicId}{$secret}";
    }

    /**
     * @return array{string|null, string}
     */
    private function parse(#[SensitiveParameter] string $token): array
    {
        return preg_match('/^ssk_([A-Za-z0-9]{'.self::ID_LENGTH.'})([A-Za-z0-9]{'.self::SECRET_LENGTH.'})$/D', $token, $parts) === 1
            ? [$parts[1], $parts[2]]
            : [null, ''];
    }

    private function hash(#[SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * A busy key would otherwise write a row on every request.
     */
    private function noteUsed(ApiKeySecret $secret): void
    {
        $due = now()->subMinutes(self::USED_EVERY);

        if ($secret->last_used_at !== null && $secret->last_used_at->isAfter($due)) {
            return;
        }

        // Asked again in the query, so of several requests at once one writes.
        ApiKeySecret::query()
            ->whereKey($secret->id)
            ->where(fn ($query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<=', $due))
            ->toBase()
            ->update(['last_used_at' => now()]);
    }
}
