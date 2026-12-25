<?php

namespace App\Http\Controllers\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Entries\EntryProposals;
use App\Http\Controllers\Controller;
use App\Models\EntryProposal;
use App\Models\SchemaModel;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * A person's decision on a change that waits for an entry.
 */
class EntryProposalController extends Controller
{
    private const GONE = 'This suggestion is no longer waiting. Somebody decided on it, or the app sent a newer one.';

    public function __construct(
        private readonly EntryManager $entries,
        private readonly EntryProposals $proposals,
        private readonly SiteAccess $access,
    ) {}

    public function accept(Request $request, SchemaModel $model, int $entry, int $proposal): RedirectResponse
    {
        $user = $this->user($request);
        $waiting = $this->waiting($user, $model, $entry, $proposal);
        $refused = $waiting === null ? self::GONE : $this->proposals->accept($model, $entry, $waiting, $user);

        return $this->back($model, $entry, $refused === null ? 'success' : 'error', $refused ?? 'Change accepted and saved.');
    }

    public function destroy(Request $request, SchemaModel $model, int $entry, int $proposal): RedirectResponse
    {
        $user = $this->user($request);
        $waiting = $this->waiting($user, $model, $entry, $proposal);

        if ($waiting === null) {
            return $this->back($model, $entry, 'error', self::GONE);
        }

        $this->proposals->dismiss($waiting, $user);

        return $this->back($model, $entry, 'success', 'Suggestion dismissed.');
    }

    /**
     * Null when it was decided on or replaced since the page was opened. One
     * of another entry gets the same, so the answer doesn't say it exists.
     */
    private function waiting(User $user, SchemaModel $model, int $entry, int $proposal): ?EntryProposal
    {
        $found = $this->entries->get($model, $entry) ?? abort(404);
        abort_unless($this->access->mayOnEntry($user, Ability::ENTRIES_UPDATE, $this->entries->createdBy($found), $model->id), 403);

        return EntryProposal::query()
            ->where('model_id', $model->id)
            ->where('entry_id', $entry)
            ->where('status', EntryProposal::WAITING)
            ->find($proposal);
    }

    private function back(SchemaModel $model, int $entry, string $type, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        return to_route('admin.models.entries.edit', ['model' => $model, 'entry' => $entry]);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
