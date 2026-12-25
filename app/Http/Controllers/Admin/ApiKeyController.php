<?php

namespace App\Http\Controllers\Admin;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\Access\SiteAccess;
use App\Api\ApiKeys;
use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\ApiKeySecret;
use App\Models\SchemaModel;
use App\Models\SiteUser;
use App\Models\User;
use App\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The keys outside programs use on this site.
 *
 * Nobody gives a key more than they hold. That is asked of what the key has
 * before a change as well as after it, since a new secret or a wider key
 * would otherwise hand them a power they lack. Revoking only takes away, so
 * it needs nothing but its own ability.
 */
class ApiKeyController extends Controller
{
    /** How long before its expiry a key is said to expire soon, in days. */
    private const SOON = 14;

    /** What the old secret may be left working for after a rotation, in minutes. */
    private const OVERLAPS = [0, 60, 24 * 60, 7 * 24 * 60];

    /** The session key a new secret waits under, sealed, for the next page. */
    private const SECRET = 'api_key_secret';

    public function __construct(
        private readonly ApiKeys $keys,
        private readonly SiteAccess $access,
        private readonly CurrentSite $site,
    ) {}

    public function index(Request $request): Response
    {
        $keys = ApiKey::query()->with(['secrets', 'creator'])->orderBy('name')->get();
        $gone = $this->makersWhoLeft($keys);

        [$revoked, $current] = $keys->partition(fn (ApiKey $key) => $key->isRevoked());

        return Inertia::render('admin/keys/Index', [
            'keys' => $current->map(fn (ApiKey $key) => $this->row($key, $gone))->values(),
            'revoked' => $revoked->sortByDesc('revoked_at')->map(fn (ApiKey $key) => $this->row($key, $gone))->values(),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->form($request, null);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);

        ['key' => $key, 'token' => $token] = $this->keys->create($this->actor($request), $data['name'], $data['files'], $data['models'], $data['expires_at']);

        return $this->showOnce($request, $key, $token);
    }

    public function show(Request $request, ApiKey $key): Response
    {
        $key->load(['secrets', 'creator', 'role']);

        $sealed = $request->session()->get(self::SECRET);

        if (is_array($sealed) && $sealed['key'] === $key->id) {
            Inertia::flash('secret', Crypt::decryptString($sealed['secret']));
        }

        $grants = $key->role->modelAbilities();
        $labels = SchemaModel::query()->whereIn('id', array_keys($grants))->orderBy('label')->pluck('label', 'id');

        return Inertia::render('admin/keys/Show', [
            'apiKey' => $this->row($key, $this->makersWhoLeft(new Collection([$key]))),
            'permissions' => $labels->map(fn (string $label, int $id) => [
                'model' => $label,
                'may' => KeyAbility::sentences($grants[$id], $label),
            ])->values(),
            'files' => KeyAbility::sentences($key->role->abilities()),
            // Someone who lacks part of what it holds may only look and revoke.
            'changeable' => $this->keys->mayChange($this->actor($request), $key),
        ]);
    }

    public function edit(Request $request, ApiKey $key): Response
    {
        abort_unless($this->keys->mayChange($this->actor($request), $key), 403);

        return $this->form($request, $key);
    }

    public function update(Request $request, ApiKey $key): RedirectResponse
    {
        abort_unless($this->keys->mayChange($this->actor($request), $key), 403);

        $data = $this->validated($request, $key);

        $this->keys->update($key, $this->actor($request), $data['name'], $data['files'], $data['models'], $data['expires_at']);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$key->name} was saved."]);

        return to_route('admin.keys.show', $key);
    }

    public function rotate(Request $request, ApiKey $key): RedirectResponse
    {
        abort_unless($this->keys->mayChange($this->actor($request), $key), 403);

        $data = $request->validate(['overlap' => ['required', 'integer', Rule::in(self::OVERLAPS)]]);

        return $this->showOnce($request, $key, $this->keys->rotate($key, $this->actor($request), (int) $data['overlap']));
    }

    public function revoke(Request $request, ApiKey $key): RedirectResponse
    {
        $this->keys->revoke($key, $this->actor($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$key->name} was revoked and no longer works."]);

        return to_route('admin.keys.index');
    }

    /**
     * Hands the secret to the key's page, which shows it this one time. A
     * session can be a row in the database, so it waits there encrypted.
     */
    private function showOnce(Request $request, ApiKey $key, string $token): RedirectResponse
    {
        $request->session()->flash(self::SECRET, ['key' => $key->id, 'secret' => Crypt::encryptString($token)]);

        return to_route('admin.keys.show', $key);
    }

    private function actor(Request $request): User
    {
        /** @var User $actor */
        $actor = $request->user();

        return $actor;
    }

    /**
     * @param  list<int>  $gone  The makers who can't use this site any more.
     * @return array<string, mixed>
     */
    private function row(ApiKey $key, array $gone): array
    {
        [$live, $old] = $key->secrets->partition(fn (ApiKeySecret $secret) => $secret->expires_at === null);
        $leaving = $key->isRevoked() ? null : $old->first(fn (ApiKeySecret $secret) => $secret->isLive());

        return [
            'id' => $key->id,
            'name' => $key->name,
            'status' => $this->status($key),
            'endsIn' => $live->first()?->last_four,
            'maker' => $key->creator?->name,
            'makerLeft' => $key->created_by === null || in_array($key->created_by, $gone, true),
            'createdAt' => $key->created_at?->toIso8601String(),
            'lastUsedAt' => $key->secrets->max('last_used_at')?->toIso8601String(),
            'expiresAt' => $key->expires_at?->toIso8601String(),
            'revokedAt' => $key->revoked_at?->toIso8601String(),
            // The secret before this one, while both work.
            'old' => $leaving === null ? null : ['endsIn' => $leaving->last_four, 'until' => $leaving->expires_at?->toIso8601String()],
        ];
    }

    /**
     * @return 'active'|'soon'|'expired'|'revoked'
     */
    private function status(ApiKey $key): string
    {
        return match (true) {
            $key->isRevoked() => 'revoked',
            $key->isExpired() => 'expired',
            $key->expires_at !== null && $key->expires_at->isBefore(now()->addDays(self::SOON)) => 'soon',
            default => 'active',
        };
    }

    /**
     * The makers of these keys who were removed from this site or are paused.
     * Their keys go on working, so the page says whose they are.
     *
     * @param  Collection<int, ApiKey>  $keys
     * @return list<int>
     */
    private function makersWhoLeft(Collection $keys): array
    {
        $makers = $keys->pluck('creator')->filter()->unique('id');
        $here = SiteUser::query()->whereIn('user_id', $makers->pluck('id'))->whereNull('suspended_at')->pluck('user_id')->map(fn ($id) => (int) $id);

        return array_values($makers
            ->reject(fn (User $maker) => $maker->is_install_owner || $here->contains($maker->id))
            ->map(fn (User $maker) => $maker->id)
            ->all());
    }

    private function form(Request $request, ?ApiKey $key): Response
    {
        $actor = $this->actor($request);
        $files = $this->keys->givable($actor);

        return Inertia::render('admin/keys/Form', [
            'apiKey' => $key === null ? null : [
                'id' => $key->id,
                'name' => $key->name,
                'expires_on' => $key->expires_at?->format('Y-m-d'),
            ],
            'files' => collect(KeyAbility::files())->map(fn (string $label, string $ability) => [
                'key' => $ability,
                'label' => $label,
                'held' => in_array($ability, $files, true),
            ])->values(),
            'filesSelected' => $key?->role->abilities() ?? [],
            'models' => SchemaModel::query()->where('status', SchemaModel::ACTIVE)->orderBy('group')->orderBy('label')->get(['id', 'label', 'group'])
                ->map(fn (SchemaModel $model) => [
                    'id' => $model->id,
                    'label' => $model->label,
                    'group' => $model->group,
                    'held' => $this->keys->givable($actor, $model->id),
                ])->values(),
            'modelRows' => $this->modelRows(),
            // An object, so a key with none stays `{}` in JSON.
            'modelSelected' => (object) ($key?->role->modelAbilities() ?? []),
            'today' => now()->format('Y-m-d'),
        ]);
    }

    /**
     * The permissions a key can hold on a model, one row each. One with a
     * narrower form carries it as `own`, and the form offers None, that or All.
     *
     * @return list<array<string, mixed>>
     */
    private function modelRows(): array
    {
        $labels = KeyAbility::entries();
        $narrower = KeyAbility::narrower();
        $rows = [];

        foreach (array_diff_key($labels, array_flip($narrower)) as $ability => $label) {
            $row = ['key' => $ability, 'label' => $label];

            if (isset($narrower[$ability])) {
                $row['own'] = ['key' => $narrower[$ability], 'label' => $labels[$narrower[$ability]]];
                $row['choices'] = $ability === Ability::ENTRIES_VIEW
                    ? ['own' => 'Published only', 'all' => 'All, drafts too']
                    : ['own' => 'Only what it created', 'all' => 'Any entry'];
            }

            if ($ability === Ability::ENTRIES_PUBLISH) {
                $row['needs'] = KeyAbility::WRITING;
                $row['hint'] = 'Without this the key can change drafts only, and what it creates or restores is a draft until a person publishes it.';
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return array{name: string, files: list<string>, models: array<int, list<string>>, expires_at: CarbonImmutable|null}
     */
    private function validated(Request $request, ?ApiKey $key): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('ss_api_keys', 'name')
                ->where(fn ($query) => $query->where('tenant_id', $this->site->tenantId())->whereNull('revoked_at'))
                ->ignore($key?->id)],
            'files' => ['present', 'array'],
            'files.*' => ['string', Rule::in(array_keys(KeyAbility::files()))],
            'models' => ['present', 'array'],
            'models.*' => ['array'],
            'models.*.*' => ['string', Rule::in(array_keys(KeyAbility::entries()))],
            'expires_on' => ['present', 'nullable', 'date_format:Y-m-d', 'before:2100-01-01'],
        ], ['name.unique' => 'Another key of this site has this name. Pick one that tells them apart.']);

        $files = array_values(array_unique($data['files']));
        $models = $this->models($data['models']);

        if ($files === [] && $models === []) {
            throw ValidationException::withMessages(['models' => 'Give the key at least one permission.']);
        }

        if ($this->keys->exceeds($this->actor($request), $files, $models)) {
            throw ValidationException::withMessages(['models' => 'You can only give permissions you hold yourself.']);
        }

        return [
            'name' => trim($data['name']),
            'files' => $files,
            'models' => $models,
            'expires_at' => $this->expiry($data['expires_on'], $key),
        ];
    }

    /**
     * @param  array<int|string, list<string>>  $asked
     * @return array<int, list<string>>
     */
    private function models(array $asked): array
    {
        $known = SchemaModel::query()->where('status', SchemaModel::ACTIVE)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $models = [];

        foreach ($asked as $id => $abilities) {
            $abilities = KeyAbility::tidy($abilities);

            if ($abilities === []) {
                continue;
            }

            if (! ctype_digit((string) $id) || ! in_array((int) $id, $known, true)) {
                throw ValidationException::withMessages(['models' => 'One of those models is not on this site.']);
            }

            $models[(int) $id] = $abilities;
        }

        return $models;
    }

    /**
     * The end of the day asked for. A day that is over is refused, except the
     * one the key already has, so an expired key can still be renamed.
     */
    private function expiry(?string $day, ?ApiKey $key): ?CarbonImmutable
    {
        if ($day === null) {
            return null;
        }

        if ($day < now()->format('Y-m-d') && $day !== $key?->expires_at?->format('Y-m-d')) {
            throw ValidationException::withMessages(['expires_on' => 'Pick today or a later day.']);
        }

        return CarbonImmutable::parse($day)->endOfDay()->startOfSecond();
    }
}
