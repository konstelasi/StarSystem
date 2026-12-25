<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ReportsInvalidSchema;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DuplicateModelRequest;
use App\Http\Requests\Admin\ImportModelRequest;
use App\Models\SchemaModel;
use App\Schema\InvalidSchemaException;
use App\Schema\PastedSchema;
use App\Schema\SaveResult;
use App\Schema\SchemaException;
use App\Schema\SchemaManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Moving a model's schema in and out as JSON, e.g. between sites or installs.
 */
class ModelTransferController extends Controller
{
    use ReportsInvalidSchema;

    public function __construct(private readonly SchemaManager $schema) {}

    public function export(Request $request, SchemaModel $model): JsonResponse|RedirectResponse
    {
        if ($model->isDeleting()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => SchemaException::text('This model is being deleted.')]);

            return to_route('admin.models.index');
        }

        return response()->json($this->schema->exportFile($model, $request->user()), 200, [
            'Content-Disposition' => 'attachment; filename="'.$model->slug.'.json"',
        ]);
    }

    public function import(ImportModelRequest $request): RedirectResponse
    {
        $data = $request->validated();

        // A file wins over pasted text. Errors go to whichever was used.
        $file = $data['file'] ?? null;
        $source = $file instanceof UploadedFile ? 'file' : 'text';
        $json = $file instanceof UploadedFile ? (string) $file->get() : PastedSchema::clean((string) ($data['text'] ?? ''));

        try {
            $result = $this->schema->import($json, $data['slug'] ?? null, $data['label'] ?? null, $request->user(), $request->boolean('leave_out_links'));
        } catch (InvalidSchemaException $e) {
            throw ValidationException::withMessages([$source => $e->getMessage()]);
        }

        $this->failIfInvalid($result, $source);

        if ($result->status === SaveResult::FAILED) {
            Inertia::flash('toast', ['type' => 'error', 'message' => (string) $result->error()]);
        } elseif ($result->leftOut !== [] && $result->model !== null) {
            Inertia::flash('toast', ['type' => 'warning', 'message' => SchemaException::text('Imported without these links: :list. Add them in the builder once their models are here.', ['list' => implode(', ', $result->leftOut)])]);
        }

        return to_route('admin.models.builder', $result->model);
    }

    public function duplicate(DuplicateModelRequest $request, SchemaModel $model): RedirectResponse
    {
        $data = $request->validated();

        try {
            $result = $this->schema->duplicate($model, $data['slug'], $data['label'], $request->user());
        } catch (SchemaException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return to_route('admin.models.index');
        }

        $this->failIfInvalid($result, 'slug');

        if ($result->status === SaveResult::FAILED) {
            Inertia::flash('toast', ['type' => 'error', 'message' => (string) $result->error()]);
        }

        return to_route('admin.models.builder', $result->model);
    }
}
