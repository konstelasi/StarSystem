<?php

namespace App\Http\Controllers\Admin;

use App\Entries\EntryManager;
use App\Http\Controllers\Controller;
use App\Models\SchemaModel;
use App\Models\User;
use App\Preview\PreviewAddress;
use App\Preview\PreviewPasses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Opens a saved entry on the site's outside website: makes a preview code and
 * sends the browser to the preview address with it. It changes nothing, so it
 * is a plain link.
 */
class EntryPreviewController extends Controller
{
    public function __invoke(Request $request, SchemaModel $model, int $entry, PreviewAddress $address, PreviewPasses $passes, EntryManager $entries): RedirectResponse
    {
        abort_if($address->hostFor($model) === null, 404);

        $found = $entries->get($model, $entry);
        abort_if($found === null || $entries->isTrashed($found), 404);

        /** @var User $user */
        $user = $request->user();

        return redirect()->away($address->with($passes->code($user, $model->id, $found->id)), 302, [
            'Cache-Control' => 'private, no-store',
            // The website is not told which page of the admin led there.
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
