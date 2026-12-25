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
    public function __construct(
        private readonly EntryManager $entries,
        private readonly EntryProposals $proposals,
        private readonly SiteAccess $access,
    ) {}

    public function accept(Request $request, SchemaModel $model, int $entry, int $proposal): RedirectResponse
    {
        $user = $this->user($request);
        $refused = $this->proposals->accept($model, $entry, $this->waitingOr404($user, $model, $entry, $proposal), $user);

        return $this->back($model, $entry, $refused === null ? 'success' : 'error', $refused ?? 'Change accepted and saved.');
    }

    public function destroy(Request $request, SchemaModel $model, int $entry, int $proposal): RedirectResponse
    {
        $user = $this->user($request);
        $this->proposals->dismiss($this->waitingOr404($user, $model, $entry, $proposal), $user);

        return $this->back($model, $entry, 'success', 'Suggestion dismissed.');
    }

    private function waitingOr404(User $user, SchemaModel $model, int $entry, int $proposal): EntryProposal
    {
        $found = $this->entries->get($model, $entry) ?? abort(404);
        abort_unless($this->access->mayOnEntry($user, Ability::ENTRIES_UPDATE, $this->entries->createdBy($found), $model->id), 403);

        return EntryProposal::query()
            ->where('model_id', $model->id)
            ->where('entry_id', $entry)
            ->where('status', EntryProposal::WAITING)
            ->findOrFail($proposal);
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
