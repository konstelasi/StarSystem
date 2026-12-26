<?php

namespace App\AiApps\Http;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\AiApps\AiAppsSwitch;
use App\AiApps\SignIn\ClientDocument;
use App\AiApps\SiteAddress;
use App\AiApps\Tools\KeyTools;
use App\Api\ApiKeys;
use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\SchemaModel;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The admin's page for AI apps: the switch, the address to give an app, and
 * the apps that are connected.
 */
class AiAppsController extends Controller
{
    public function __construct(
        private readonly AiAppsSwitch $switch,
        private readonly ApiKeys $keys,
        private readonly ActivityLog $activity,
        private readonly KeyTools $tools,
    ) {}

    public function index(Request $request): Response
    {
        $person = $this->person($request);
        $keys = ApiKey::query()->with(['secrets', 'creator', 'role'])->whereNotNull('ai_app_id')->whereNull('revoked_at')->orderBy('name')->get();
        $labels = SchemaModel::query()->pluck('label', 'id')->all();

        return Inertia::render('admin/ai-apps/Index', [
            'on' => $this->switch->isOn(),
            'address' => SiteAddress::of($request)->endpoint(),
            'encrypted' => SiteAddress::mayCarrySecrets($request),
            'maySwitchOn' => $person->can(Ability::KEYS_CREATE),
            'maySwitchOff' => $person->can(Ability::KEYS_REVOKE),
            'mayDisconnect' => $person->can(Ability::KEYS_REVOKE),
            'apps' => $keys->map(fn (ApiKey $key) => [
                'id' => $key->id,
                'name' => $key->name,
                'host' => ClientDocument::hostOf((string) $key->ai_app_id),
                'person' => $key->creator?->name,
                'connectedAt' => $key->ai_app_connected_at?->toIso8601String(),
                'lastUsedAt' => $key->secrets->max('last_used_at')?->toIso8601String(),
                'expiresAt' => $key->expires_at?->toIso8601String(),
                'expired' => $key->isExpired(),
                'may' => $this->may($key, $labels),
            ])->all(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];
        $on = filter_var($on, FILTER_VALIDATE_BOOL);

        abort_unless($this->person($request)->can($on ? Ability::KEYS_CREATE : Ability::KEYS_REVOKE), 403);

        if ($on !== $this->switch->isOn()) {
            $this->switch->set($on);
            $this->activity->record($on ? ActivityAction::AI_APPS_SWITCHED_ON : ActivityAction::AI_APPS_SWITCHED_OFF);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $on
            ? 'AI apps can connect to this site now.'
            : 'AI apps can\'t reach this site any more. Their connections come back when you switch this on again.']);

        return to_route('admin.ai-apps.index');
    }

    public function destroy(Request $request, ApiKey $key): RedirectResponse
    {
        abort_if($key->ai_app_id === null, 404);

        $this->keys->revoke($key, $this->person($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$key->name} was disconnected."]);

        return to_route('admin.ai-apps.index');
    }

    /**
     * What the app may do, one line for each model.
     *
     * @param  array<int, string>  $labels
     * @return list<string>
     */
    private function may(ApiKey $key, array $labels): array
    {
        $lines = [];

        foreach ($key->role->modelAbilities() as $modelId => $abilities) {
            if (isset($labels[$modelId])) {
                array_push($lines, ...KeyAbility::sentences($abilities, $labels[$modelId]));
            }
        }

        return [...$lines, ...KeyAbility::sentences($key->role->abilities()), ...$this->tools->sentences($key)];
    }

    private function person(Request $request): User
    {
        /** @var User $person */
        $person = $request->user();

        return $person;
    }
}
