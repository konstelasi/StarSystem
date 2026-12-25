<?php

namespace App\Ai\Http;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Ai\PageSuggester;
use App\Http\Controllers\Controller;
use App\Models\SchemaModel;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Proposes blocks for an empty blocks field of the entry form, which adds the
 * ones the person takes as unsaved changes.
 */
class SuggestBlocksController extends Controller
{
    public function __invoke(Request $request, SchemaModel $model, PageSuggester $suggester, SiteAccess $access): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Only for someone who could write these texts by hand.
        abort_unless($access->allows($user, Ability::ENTRIES_CREATE, $model->id) || $access->allows($user, Ability::ENTRIES_UPDATE, $model->id), 403);
        abort_if($model->isDeleting(), 404);

        $input = $request->validate([
            'field' => ['required', 'uuid'],
            'request' => ['required', 'string', 'max:2000'],
        ], ['request.required' => 'Say what the page should be about.']);

        $field = $model->fields()->whereKey(strtolower($input['field']))->where('type', 'blocks')->firstOrFail();

        return response()->json(['blocks' => $suggester->suggest($field, $model->label, $input['request'])]);
    }
}
