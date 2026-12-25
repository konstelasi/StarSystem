<?php

namespace App\Access;

use App\Models\ApiKey;
use App\Models\Role;
use App\Models\SiteInvite;
use App\Models\SiteUser;
use App\Models\User;
use App\Sites\CurrentSite;

/**
 * Answers one question: may this account do this on the current site?
 *
 * The install owner may do anything on every site. Everyone else holds the
 * abilities of the role their membership of the current site gives them, and
 * none at all on a site they don't belong to.
 *
 * The account an API key acts as holds what its key may do, but is no member
 * and never signs in.
 *
 * A role holds an ability for every model, or for particular models only.
 * Asked about one model, the account holds it if it holds it for every model
 * or for that one. Asked about no model in particular, as a route is, it
 * holds it if it holds it for any model at all, and the page then asks again
 * about the model it is on.
 *
 * A request asks many times, so the lookup runs once per account and site
 * and is remembered. Call forget() after changing a membership or a role
 * within the same request.
 */
class SiteAccess
{
    /** @var array<string, array{role: Role|null, grants: Grants, suspended: bool}> */
    private array $remembered = [];

    public function __construct(
        private readonly CurrentSite $site,
        private readonly AbilityRegistry $registry,
    ) {}

    /**
     * Whether the account holds the ability, or its own-entries form, for
     * this model, or for any model when none is given. That makes this the
     * question for a route, which can't know which entry is coming. A page
     * that does know the entry asks mayOnEntry() as well.
     */
    public function allows(User $user, string $ability, ?int $modelId = null): bool
    {
        return $user->is_install_owner || $this->lookup($user)['grants']->allows($ability, $modelId);
    }

    /**
     * Whether the account may do this to an entry whose author is $authorId:
     * it holds the ability for every entry, or holds its own-entries form and
     * made this one. An entry with no author is nobody's own. Pass the model
     * the entry belongs to, so what the account holds for that model counts.
     */
    public function mayOnEntry(User $user, string $ability, ?int $authorId, ?int $modelId = null): bool
    {
        return $user->is_install_owner || $this->lookup($user)['grants']->allowsOnEntry($ability, $authorId, $user->id, $modelId);
    }

    /**
     * What the account holds counted the way handing out is: an ability for
     * every entry also stands for its own-entries form, so whoever may edit
     * all entries may give a role the right to edit only a person's own.
     * Pass a model to count what the account holds for that model as well.
     *
     * @return list<string>
     */
    public function effective(User $user, ?int $modelId = null): array
    {
        return $this->grants($user)->effective($modelId);
    }

    /**
     * Which of $abilities the actor doesn't effectively hold, for every model
     * or for the one given.
     *
     * @param  list<string>  $abilities
     * @return list<string>
     */
    public function lacks(User $actor, array $abilities, ?int $modelId = null): array
    {
        return $actor->is_install_owner ? [] : array_values(array_diff($abilities, $this->effective($actor, $modelId)));
    }

    /**
     * Every ability the account holds on the current site for every model.
     * What a page is sent to hide what the account can't use.
     *
     * @return list<string>
     */
    public function abilities(User $user): array
    {
        return $this->grants($user)->abilities;
    }

    /**
     * What the account holds for particular models and not for all of them,
     * by model id. The install owner and the Administrator hold everything
     * for every model, so they have none here.
     *
     * @return array<int, list<string>>
     */
    public function modelAbilities(User $user): array
    {
        return $this->grants($user)->models;
    }

    /**
     * Everything the account holds on the current site. The install owner
     * holds every ability for every model.
     */
    public function grants(User $user): Grants
    {
        return $user->is_install_owner ? new Grants($this->registry->all()) : $this->lookup($user)['grants'];
    }

    /**
     * The role the account holds on the current site. Null for the install
     * owner without a membership, and for someone who isn't a member.
     */
    public function role(User $user): ?Role
    {
        return $this->lookup($user)['role'];
    }

    /**
     * Whether $actor may hand out $role: only a role whose every ability
     * the actor holds too, for every model and for each model it names.
     * Without this, someone allowed to change roles could make themselves,
     * or a friend, an administrator. Only an Administrator or the install
     * owner hands out the Administrator role, which holds abilities added
     * later too.
     */
    public function canAssign(User $actor, Role $role): bool
    {
        $own = $this->role($actor);

        if ($actor->is_install_owner || $own?->isAdministrator()) {
            return true;
        }

        if ($role->isAdministrator()) {
            return false;
        }

        // The abilities of a switched off module count as if it were on, or
        // switching it on would reveal that more was given than the giver had.
        $dormant = array_diff($role->abilities(), $this->registry->all());

        if (array_diff($dormant, $own?->abilities() ?? []) !== []) {
            return false;
        }

        if ($this->lacks($actor, $this->registry->known($role->abilities())) !== []) {
            return false;
        }

        foreach ($role->modelAbilities() as $modelId => $abilities) {
            if ($this->lacks($actor, $this->registry->known($abilities), $modelId) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the account may use the current site at all.
     */
    public function isMember(User $user): bool
    {
        return $user->is_install_owner || $this->lookup($user)['role'] !== null;
    }

    /**
     * Whether the account belongs to the current site but has been paused.
     * The install owner can't be paused.
     */
    public function isSuspended(User $user): bool
    {
        return ! $user->is_install_owner && $this->lookup($user)['suspended'];
    }

    /**
     * Whether the account has a membership of any other site. What an
     * administrator does to an account here must not reach into those sites,
     * where the account may hold a higher role than theirs.
     */
    public function belongsToOtherSites(User $user): bool
    {
        return SiteUser::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('tenant_id', '!=', $this->site->tenantId())
            ->exists();
    }

    /**
     * Whether $actor may change, pause or remove this membership. Never their
     * own, never the install owner's, and never one that holds a role with an
     * ability the actor lacks, since that would let them reach above
     * themselves.
     */
    public function mayManage(User $actor, SiteUser $member): bool
    {
        return $member->user_id !== $actor->id
            && ! $member->user->is_install_owner
            && $this->canAssign($actor, $member->role);
    }

    /**
     * Whether the account may sign in on the current site: it belongs here,
     * or it holds an invitation here that it has yet to accept.
     */
    public function maySignIn(User $user): bool
    {
        if ($user->is_api_key) {
            return false;
        }

        if ($this->isMember($user)) {
            return true;
        }

        // A paused account is turned away, whatever invitation it still holds.
        if ($this->isSuspended($user)) {
            return false;
        }

        // Signing in opens nothing but the invitation. Accepting it still asks
        // for a confirmed address.
        return $this->site->has() && SiteInvite::query()
            ->where('email', $user->email)
            ->whereNull('accepted_at')
            ->where('expires_at', '>', now())
            ->exists();
    }

    public function forget(): void
    {
        $this->remembered = [];
    }

    /**
     * @return array{role: Role|null, grants: Grants, suspended: bool}
     */
    private function lookup(User $user): array
    {
        if (! $this->site->has()) {
            return $this->nothing();
        }

        $key = $this->site->tenantId().':'.$user->id;

        return $this->remembered[$key] ??= $this->load($user);
    }

    /**
     * @return array{role: Role|null, grants: Grants, suspended: bool}
     */
    private function load(User $user): array
    {
        if ($user->is_api_key) {
            $key = ApiKey::query()->with('role')->where('user_id', $user->id)->first();

            return [...$this->nothing(), 'grants' => $key?->grants() ?? new Grants];
        }

        $membership = SiteUser::query()->with('role')->where('user_id', $user->id)->first();

        if ($membership === null) {
            return $this->nothing();
        }

        // A paused membership keeps its role but holds no abilities and doesn't count as one.
        if ($membership->suspended_at !== null) {
            return [...$this->nothing(), 'suspended' => true];
        }

        return [
            'role' => $membership->role,
            'grants' => new Grants(
                $this->registry->known($membership->role->abilities()),
                // Only what can be given per model counts, whatever the table holds.
                array_map(
                    fn (array $abilities) => array_values(array_intersect($this->registry->known($abilities), Ability::modelScoped())),
                    $membership->role->modelAbilities(),
                ),
            ),
            'suspended' => false,
        ];
    }

    /**
     * @return array{role: null, grants: Grants, suspended: false}
     */
    private function nothing(): array
    {
        return ['role' => null, 'grants' => new Grants, 'suspended' => false];
    }
}
