<?php

namespace App\Http\Controllers\Admin;

use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Security\TwoFactorRequirement;
use App\Sites\CurrentSite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Saves which roles must sign in with two-factor on this site.
 *
 * It refuses a list that would cover the person saving it before they have
 * turned two-factor on, since they would be locked out of this very page.
 * A role is added to or taken off the list only by someone who could give it.
 */
class TwoFactorRequirementController extends Controller
{
    public function __construct(
        private readonly TwoFactorRequirement $requirement,
        private readonly CurrentSite $site,
        private readonly ActivityLog $activity,
        private readonly SiteAccess $access,
    ) {}

    public function __invoke(Request $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $request->validate([
            'roles' => ['present', 'array'],
            'roles.*' => ['integer', Rule::exists('ss_roles', 'id')->where(
                fn ($query) => $query->whereNull('tenant_id')->orWhere('tenant_id', $this->site->tenantId()),
            )],
        ]);

        $ids = array_values(array_unique(array_map(intval(...), $request->array('roles'))));
        $before = $this->requirement->roleIds();
        $changed = [...array_diff($ids, $before), ...array_diff($before, $ids)];

        // A deleted role may still be in the old list, and is nobody's to give.
        foreach (Role::available()->whereIn('id', $changed)->get() as $role) {
            abort_unless($this->access->canAssign($actor, $role), 403);
        }

        if ($this->requirement->appliesTo($actor, $ids) && ! $actor->hasEnabledTwoFactorAuthentication()) {
            throw ValidationException::withMessages([
                'roles' => 'This would apply to you, and you have not turned on two-factor yet. Turn it on in your security settings first.',
            ]);
        }

        if ($changed !== []) {
            $this->requirement->setRoleIds($ids);

            $this->activity->record(ActivityAction::TWO_FACTOR_REQUIREMENT_CHANGED, null, [
                'roles' => Role::query()->whereIn('id', $ids)->orderBy('id')->pluck('name')->all(),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Two-factor requirement saved.']);

        return to_route('admin.roles.index');
    }
}
