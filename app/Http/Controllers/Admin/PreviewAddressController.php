<?php

namespace App\Http\Controllers\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Preview\PreviewAddress;
use App\PublicAccess\PublicAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Where drafts open on a website built elsewhere. Whoever controls that
 * address receives every entry somebody previews, so saving it takes the
 * right to view the entries of every model, and removing it takes less.
 *
 * The activity log gets the host only, since the rest can hold something
 * private.
 */
class PreviewAddressController extends Controller
{
    private const EVERY_MODEL = 'You need to be able to view the entries of every model to set this, because they are previewed there.';

    public function __construct(
        private readonly PreviewAddress $address,
        private readonly SiteAccess $access,
        private readonly ActivityLog $activity,
    ) {}

    public function edit(Request $request, PublicAccess $public): Response
    {
        return Inertia::render('admin/PreviewAddress', [
            'address' => $this->address->get(),
            'viewsEveryModel' => $this->viewsEveryModel($request),
            'hasPublicModel' => $public->models() !== [],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        if (! $this->viewsEveryModel($request)) {
            throw ValidationException::withMessages(['address' => self::EVERY_MODEL]);
        }

        $address = $request->input('address');
        $address = is_string($address) ? $address : '';
        $problem = $this->address->problem($address);

        if ($problem !== null) {
            throw ValidationException::withMessages(['address' => $problem]);
        }

        if ($this->address->set($address)) {
            $this->activity->record(ActivityAction::PREVIEW_ADDRESS_SET, with: ['host' => $this->address->host()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Preview address saved.']);

        return to_route('admin.preview-address.edit');
    }

    public function destroy(): RedirectResponse
    {
        $host = $this->address->host();

        if ($this->address->forget()) {
            $this->activity->record(ActivityAction::PREVIEW_ADDRESS_REMOVED, with: ['host' => $host]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Preview address removed.']);

        return to_route('admin.preview-address.edit');
    }

    private function viewsEveryModel(Request $request): bool
    {
        /** @var User $user */
        $user = $request->user();

        return $this->access->lacks($user, [Ability::ENTRIES_VIEW]) === [];
    }
}
