<?php

namespace App\AiApps;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\AiApps\SignIn\Choice;
use App\AiApps\SignIn\ClientDocument;
use App\Api\ApiKeys;
use App\Models\ApiKey;
use App\Models\User;
use App\Security\TwoFactorRequirement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The AI apps people connected to the current site by signing in. Each one
 * works with a key like any other, so what an app may do is asked where it
 * is asked for every key. This only says who may connect one, and marks the
 * key with the app it was made for.
 */
final class ConnectedApps
{
    /** What no tool uses, so no app is given it by signing in. */
    public const NOT_OFFERED = [
        Ability::ENTRIES_RESTORE, Ability::ENTRIES_RESTORE_OWN,
        Ability::ENTRIES_DELETE, Ability::ENTRIES_DELETE_OWN,
    ];

    public function __construct(
        private readonly ApiKeys $keys,
        private readonly SiteAccess $access,
        private readonly TwoFactorRequirement $twoFactor,
        private readonly ActivityLog $activity,
    ) {}

    /**
     * Connecting an app is making a key, so it asks the same.
     */
    public function mayConnect(User $person): bool
    {
        return $this->access->isMember($person)
            && $this->access->allows($person, Ability::KEYS_CREATE)
            && ! $this->twoFactor->blocks($person);
    }

    /**
     * Whether the person may go on with this key: it was made for the same
     * app by them, and they may change and rotate it.
     */
    public function mayRenew(User $person, ApiKey $key, string $appId): bool
    {
        return $key->ai_app_id === $appId
            && $key->created_by === $person->id
            && $this->access->allows($person, Ability::KEYS_UPDATE)
            && $this->keys->mayChange($person, $key);
    }

    /**
     * The keys the person could renew for this app, the last connected first.
     *
     * @return Collection<int, ApiKey>
     */
    public function renewable(User $person, string $appId): Collection
    {
        return ApiKey::query()
            ->with(['role', 'secrets'])
            ->where('ai_app_id', $appId)
            ->where('created_by', $person->id)
            ->whereNull('revoked_at')
            ->orderByDesc('ai_app_connected_at')
            ->get()
            ->filter(fn (ApiKey $key) => $this->mayRenew($person, $key, $appId))
            ->values();
    }

    /**
     * Whether the person may give all of this to an app.
     *
     * @param  list<string>  $files
     * @param  array<int, list<string>>  $models
     * @param  array<string, string>  $tools  Tools of modules, as KeyTools::sync() takes them.
     */
    public function mayGive(User $person, array $files, array $models, array $tools = []): bool
    {
        foreach ($models as $abilities) {
            if (array_intersect($abilities, self::NOT_OFFERED) !== []) {
                return false;
            }
        }

        return ! $this->keys->exceeds($person, $files, $models, $tools);
    }

    /**
     * What the person may give an app for one model, or for the files.
     *
     * @return list<string>
     */
    public function givable(User $person, ?int $modelId = null): array
    {
        return array_values(array_diff($this->keys->givable($person, $modelId), self::NOT_OFFERED));
    }

    /**
     * Makes the app's key, or gives the one it had a new secret and ends the
     * old one. Everything the person may do is asked again here, since they
     * chose a moment ago and may have lost it since.
     *
     * @return array{key: ApiKey, token: string}|null Null when they may not any more.
     */
    public function connect(User $person, string $appId, string $appName, Choice $choice): ?array
    {
        if (! $this->mayConnect($person) || ! $this->mayGive($person, $choice->files, $choice->models, $choice->tools)) {
            return null;
        }

        $key = $choice->renews === null ? null : ApiKey::query()->with('role')->find($choice->renews);

        if ($choice->renews !== null && ($key === null || ! $this->mayRenew($person, $key, $appId))) {
            return null;
        }

        $name = $this->freeName($choice->name, $key);

        if ($key === null) {
            ['key' => $made, 'token' => $token] = $this->keys->create($person, $name, $choice->files, $choice->models, $choice->expiresAt, $choice->tools);
        } else {
            $made = $key;
            $this->keys->update($key, $person, $name, $choice->files, $choice->models, $choice->expiresAt, $choice->tools);
            $token = $this->keys->rotate($key, $person);
        }

        $made->forceFill(['ai_app_id' => $appId, 'ai_app_name' => $appName, 'ai_app_connected_at' => CarbonImmutable::now()])->save();

        $this->activity->record(
            $key === null ? ActivityAction::AI_APP_CONNECTED : ActivityAction::AI_APP_RENEWED,
            $made,
            ['host' => ClientDocument::hostOf($appId)],
            $person,
        );

        return ['key' => $made, 'token' => $token];
    }

    /**
     * The name, or the name with the first number no working key has.
     */
    public function freeName(string $name, ?ApiKey $except = null): string
    {
        $taken = fn (string $name) => ApiKey::query()
            ->where('name', $name)
            ->whereNull('revoked_at')
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except?->id))
            ->exists();

        $free = $name;

        for ($n = 2; $taken($free); $n++) {
            $free = mb_substr($name, 0, 100 - strlen(" {$n}"))." {$n}";
        }

        return $free;
    }

    /**
     * @return array<string, string> Label by ability, without what an app is never given.
     */
    public static function entryAbilities(): array
    {
        return array_diff_key(KeyAbility::entries(), array_flip(self::NOT_OFFERED));
    }
}
