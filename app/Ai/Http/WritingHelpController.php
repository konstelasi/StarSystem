<?php

namespace App\Ai\Http;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Ai\WritingHelp;
use App\Blocks\BlockTypeRegistry;
use App\Http\Controllers\Controller;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Suggests text for one field of the entry form. It works on what the
 * person's form sends and saves nothing.
 */
class WritingHelpController extends Controller
{
    public function __invoke(Request $request, SchemaModel $model, WritingHelp $help, SiteAccess $access): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Only for someone who could write this text by hand.
        abort_unless($access->allows($user, Ability::ENTRIES_CREATE, $model->id) || $access->allows($user, Ability::ENTRIES_UPDATE, $model->id), 403);
        abort_if($model->isDeleting(), 404);

        $longest = WritingHelp::LONGEST_TEXT;

        $input = $request->validate([
            'field' => ['required', 'uuid'],
            'action' => ['required', Rule::in(WritingHelp::ACTIONS)],
            'text' => ['nullable', 'required_unless:action,draft', 'string', "max:{$longest}"],
            'request' => ['nullable', 'required_if:action,draft', 'string', 'max:1000'],
            'language' => ['nullable', 'required_if:action,translate', 'string', 'max:40'],
            // For a text inside a block: the block's type, and which of its values.
            'block' => ['nullable', 'string', 'max:100'],
            'value' => ['nullable', 'required_with:block', 'string', 'max:32'],
        ], [
            'text.required_unless' => 'There is no text in this field yet.',
            'text.max' => "This text is too long to send. The limit is {$longest} characters.",
            'request.required_if' => 'Say what the text should be about.',
            'language.required_if' => 'Name the language to translate to.',
        ]);

        $field = ($input['block'] ?? null) === null
            ? $model->fields()->whereKey(strtolower($input['field']))->whereIn('type', WritingHelp::TYPES)->firstOrFail()
            : $this->inBlock($model, $input['field'], $input['block'], $input['value']);

        return response()->json([
            'text' => $help->suggest($field, $model->label, $input['action'], $input['text'] ?? '', $input['request'] ?? null, $input['language'] ?? null),
        ]);
    }

    /**
     * One value of a block in a blocks field of the model, as a field of its
     * own. It is named with its block, so the provider knows what it writes.
     */
    private function inBlock(SchemaModel $model, string $uuid, string $block, string $key): SchemaField
    {
        $model->fields()->whereKey(strtolower($uuid))->where('type', 'blocks')->firstOrFail();

        $type = app(BlockTypeRegistry::class)->find($block);
        $value = $type?->value($key);

        abort_unless($type !== null && $value !== null && in_array($value->type, WritingHelp::TYPES, true), 404);

        return $value->field()->forceFill(['label' => "{$value->label} of a {$type->label()}"]);
    }
}
