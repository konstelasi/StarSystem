<?php

namespace App\Ai\Http;

use App\Ai\FieldSuggester;
use App\Http\Controllers\Controller;
use App\Models\SchemaModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Proposes fields for the model builder, which adds the ones the person
 * keeps as unsaved changes.
 */
class SuggestFieldsController extends Controller
{
    public function __invoke(Request $request, SchemaModel $model, FieldSuggester $suggester): JsonResponse
    {
        abort_if($model->isDeleting(), 404);

        $input = $request->validate([
            'description' => ['required', 'string', 'max:2000'],
            // The labels as the builder shows them now, unsaved ones included.
            'existing' => ['present', 'array', 'list', 'max:300'],
            'existing.*' => ['nullable', 'string', 'max:255'],
        ], ['description.required' => 'Describe what each entry should hold.']);

        return response()->json($suggester->suggest($model->label, $input['description'], array_values(array_filter($input['existing']))));
    }
}
