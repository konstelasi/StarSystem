<?php

namespace App\Http\Controllers\Admin;

use App\Access\Ability;
use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Files\UploadLimits;
use App\Http\Controllers\Controller;
use App\Import\WordPress\ImportFolder;
use App\Import\WordPress\ImportRunner;
use App\Import\WordPress\ModelPlanner;
use App\Import\WordPress\WxrException;
use App\Import\WordPress\WxrReader;
use App\Models\SchemaModel;
use App\Models\User;
use App\Models\WordPressImport;
use App\Models\WordPressImportLink;
use App\Models\WordPressImportRow;
use App\PublicAccess\PublishRule;
use App\Schema\SchemaManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Import page: give it a WordPress export, choose what to bring, and
 * watch it come in one short request at a time.
 */
class ImportController extends Controller
{
    /** The most rows the report lists. */
    private const MOST_NOTES = 200;

    public function __construct(
        private readonly ImportFolder $folder,
        private readonly ActivityLog $activity,
    ) {}

    public function index(UploadLimits $limits): Response
    {
        $imports = WordPressImport::query()->orderByDesc('id')->limit(20)->get();

        return Inertia::render('admin/import/Index', [
            'imports' => $imports->map(fn (WordPressImport $import) => [
                'id' => $import->id,
                'fileName' => $import->file_name,
                'status' => $import->status,
                'startedAt' => $import->created_at?->toIso8601String(),
            ])->values(),
            'placed' => $this->folder->placed(),
            'folder' => $this->folder->shown(),
            'maxUpload' => UploadLimits::human($limits->maxFileBytes()),
        ]);
    }

    public function store(Request $request, UploadLimits $limits, WxrReader $reader): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:'.intdiv(min($limits->maxFileBytes(), PHP_INT_MAX - 1), 1024)]]);

        $upload = $request->file('file');
        $name = 'upload-'.bin2hex(random_bytes(16)).'.xml';
        $path = $this->folder->path().'/'.$name;
        File::move((string) $upload->getRealPath(), $path);

        try {
            return $this->open($reader, $path, $upload->getClientOriginalName(), true, $request->user());
        } catch (ValidationException $e) {
            File::delete($path);

            throw $e;
        }
    }

    public function pick(Request $request, WxrReader $reader): RedirectResponse
    {
        $validated = $request->validate(['name' => ['required', 'string']]);
        $name = $validated['name'];

        // Only a name the folder itself listed, so no path can be slipped in.
        if (! in_array($name, array_column($this->folder->placed(), 'name'), true)) {
            throw ValidationException::withMessages(['file' => 'That file is no longer in the import folder.']);
        }

        return $this->open($reader, $this->folder->path().'/'.$name, $name, false, $request->user());
    }

    public function show(WordPressImport $import, SchemaManager $schema): Response
    {
        $summary = $import->summary ?? [];
        $types = [];

        // The most common type first. MySQL stores the keys of a JSON column in an order of its own.
        $found = $summary['types'] ?? [];
        ksort($found);
        arsort($found);

        foreach ($found as $type => $count) {
            $label = Str::headline(Str::plural((string) $type));
            $slug = Str::slug((string) Str::plural((string) $type), '_') ?: 'imported';
            $slug = preg_match('/^[a-z]/', $slug) ? $slug : "wp_{$slug}";

            for ($i = 2, $free = $slug; $schema->slugProblem($free) !== null; $i++) {
                $free = "{$slug}_{$i}";
            }

            $types[] = ['type' => (string) $type, 'count' => $count, 'label' => $label, 'slug' => $free];
        }

        $counts = WordPressImportRow::query()
            ->where('import_id', $import->id)
            ->selectRaw('state, count(*) as total')
            ->groupBy('state')
            ->pluck('total', 'state');

        return Inertia::render('admin/import/Show', [
            'import' => [
                'id' => $import->id,
                'fileName' => $import->file_name,
                'status' => $import->status,
                'error' => $import->error,
                'source' => $import->source,
            ],
            'summary' => [
                'types' => $types,
                'categories' => count($summary['categories'] ?? []),
                'tags' => count($summary['tags'] ?? []),
                'authors' => array_values($summary['authors'] ?? []),
                'media' => $summary['media'] ?? 0,
                'hosts' => $summary['hosts'] ?? [],
                'sourceHost' => (string) strtok($import->source, '/'),
            ],
            'progress' => [
                'waiting' => (int) ($counts[WordPressImportRow::WAITING] ?? 0),
                'done' => (int) ($counts[WordPressImportRow::DONE] ?? 0),
                'skipped' => (int) ($counts[WordPressImportRow::SKIPPED] ?? 0),
                'failed' => (int) ($counts[WordPressImportRow::FAILED] ?? 0),
            ],
            'report' => WordPressImportRow::query()
                ->where('import_id', $import->id)
                ->whereNotNull('notes')
                // Posts already here need no checking, and would crowd out the rest.
                ->where('state', '!=', WordPressImportRow::SKIPPED)
                ->orderByRaw('state = ? desc', [WordPressImportRow::FAILED])
                ->orderBy('position')
                ->limit(self::MOST_NOTES)
                ->get()
                ->map(fn (WordPressImportRow $row) => [
                    'id' => $row->id,
                    'title' => $row->payload['title'] ?: "WordPress id {$row->wp_id}",
                    'type' => $row->post_type,
                    'failed' => $row->state === WordPressImportRow::FAILED,
                    'notes' => $row->notes,
                ])->values(),
            'models' => $import->status === WordPressImport::READY ? $this->models() : [],
            'sources' => array_map(fn (array $source) => ['label' => $source['label'], 'accepts' => $source['accepts']], ModelPlanner::SOURCES),
            'can' => [
                'createModels' => Gate::allows(Ability::MODELS_CREATE) && Gate::allows(Ability::ENTRIES_CREATE),
                'upload' => Gate::allows(Ability::MEDIA_UPLOAD),
            ],
        ]);
    }

    /**
     * Takes the choices, makes the models asked for and sets the import
     * going. Everything is checked before the first model is made.
     */
    public function start(Request $request, WordPressImport $import, ModelPlanner $planner, SchemaManager $schema, PublishRule $publishing): RedirectResponse
    {
        // One start at a time, or two clicks would make the new models twice.
        return Cache::lock("wp-import-start:{$import->id}", 300)
            ->get(fn () => $this->begin($request, $import->refresh(), $planner, $schema, $publishing)) ?: abort(409);
    }

    private function begin(Request $request, WordPressImport $import, ModelPlanner $planner, SchemaManager $schema, PublishRule $publishing): RedirectResponse
    {
        abort_unless($import->status === WordPressImport::READY, 409);

        $input = $request->validate([
            'types' => ['present', 'array'],
            'types.*.type' => ['required', 'string'],
            'types.*.model_id' => ['nullable', 'integer'],
            'types.*.slug' => ['nullable', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_-]*$/'],
            'types.*.label' => ['nullable', 'string', 'max:100'],
            'types.*.mapping' => ['nullable', 'array'],
            'types.*.mapping.*' => ['nullable', 'string'],
            'media' => ['required', 'boolean'],
            'hosts' => ['present', 'array'],
            'hosts.*' => ['string'],
        ], [
            'types.*.slug.regex' => 'Use small letters, digits, dashes and underscores, starting with a letter.',
            'types.*.slug.max' => 'Use an address name of at most :max characters.',
            'types.*.label.max' => 'Use a name of at most :max characters.',
        ]);

        $targets = [];
        $create = [];

        foreach ($input['types'] as $choice) {
            $type = $choice['type'];

            if (! isset($import->summary['types'][$type])) {
                $this->refuse('That content type is not in the export.');
            }

            if ($choice['model_id'] ?? null) {
                $model = SchemaModel::query()->where('status', SchemaModel::ACTIVE)->whereKey($choice['model_id'])->first();

                if ($model === null || ! Gate::allows(Ability::ENTRIES_CREATE, $model)) {
                    $this->refuse('You can\'t add entries to the model picked for '.$type.'.');
                }

                // Where all is public and there is no box to leave unticked.
                $public = $publishing->problems($model, [], null, $request->user())[''][0] ?? null;

                if ($public !== null) {
                    $this->refuse($public);
                }

                $mapping = array_filter($choice['mapping'] ?? [], is_string(...));
                $mapping = array_filter($mapping, fn (string $key) => $key !== '');
                $problems = ModelPlanner::problems($model, $mapping);

                if ($problems !== []) {
                    $this->refuse($problems[0]);
                }

                $targets[$type] = ['model_id' => $model->id, 'mapping' => $mapping];

                continue;
            }

            if (! Gate::allows(Ability::MODELS_CREATE) || ! Gate::allows(Ability::ENTRIES_CREATE)) {
                $this->refuse('You can\'t create models, so pick an existing one for '.$type.'.');
            }

            $slug = (string) ($choice['slug'] ?? '');
            $label = trim((string) ($choice['label'] ?? ''));

            if ($slug === '' || $label === '') {
                $this->refuse('Give the new model for '.$type.' a name and an address name.');
            }

            if (($taken = $schema->slugProblem($slug)) !== null || isset($create[$slug])) {
                $this->refuse($taken ?? "Two new models can't share the address name {$slug}.");
            }

            $create[$slug] = [$type, $label];
        }

        $hosts = [];

        if ($input['media']) {
            Gate::authorize(Ability::MEDIA_UPLOAD);
            $known = [...($import->summary['hosts'] ?? []), (string) strtok($import->source, '/')];
            $hosts = array_values(array_unique(array_intersect($input['hosts'], $known)));
        }

        if ($targets === [] && $create === [] && $hosts === []) {
            $this->refuse('Choose something to bring in.');
        }

        foreach ($create as $slug => [$type, $label]) {
            $result = $planner->create((string) $slug, $label, $request->user());

            if (! $result->succeeded() || $result->model === null) {
                $this->refuse($result->error() ?? "The model {$label} could not be created.");
            }

            $targets[$type] = ['model_id' => $result->model->id, 'mapping' => ModelPlanner::ownMapping()];
        }

        $left = WordPressImportRow::query()->where('import_id', $import->id);

        if ($hosts === []) {
            (clone $left)->where('kind', WordPressImportRow::MEDIA)->update(['state' => WordPressImportRow::IGNORED]);
        }

        (clone $left)->where('kind', WordPressImportRow::POST)
            ->whereNotIn('post_type', array_keys($targets))
            ->update(['state' => WordPressImportRow::IGNORED]);

        $import->update([
            'status' => WordPressImport::IMPORTING,
            'created_by' => $request->user()?->id,
            'options' => ['types' => $targets, 'hosts' => $hosts],
        ]);
        $this->activity->record(ActivityAction::IMPORT_STARTED, $import->file_name);

        return to_route('admin.import.show', $import);
    }

    public function step(WordPressImport $import, ImportRunner $runner): JsonResponse
    {
        $worked = $runner->step($import);
        $import->refresh();

        return response()->json([
            'status' => $import->status,
            'busy' => ! $worked,
            'waiting' => WordPressImportRow::query()->where('import_id', $import->id)->where('state', WordPressImportRow::WAITING)->count(),
            'read' => $import->scanned,
        ]);
    }

    public function undo(WordPressImport $import): RedirectResponse
    {
        abort_unless(in_array($import->status, [WordPressImport::DONE, WordPressImport::IMPORTING], true), 409);

        $models = WordPressImportLink::query()
            ->where('import_id', $import->id)
            ->where('kind', WordPressImportLink::ENTRY)
            ->distinct()
            ->pluck('model_id');

        foreach (SchemaModel::query()->whereIn('id', $models)->get() as $model) {
            Gate::authorize(Ability::ENTRIES_TRASH, $model);
        }

        $import->update(['status' => WordPressImport::UNDOING]);

        return to_route('admin.import.show', $import);
    }

    /**
     * Forgets an import and removes its copy of the file. What it brought in
     * stays, and so does the record of which WordPress ids it was.
     */
    public function destroy(WordPressImport $import): RedirectResponse
    {
        abort_if($import->status === WordPressImport::UNDOING, 409);

        if ($import->uploaded && $import->path !== null) {
            File::delete($import->path);
        }

        $import->delete();

        return to_route('admin.import.index');
    }

    private function open(WxrReader $reader, string $path, string $name, bool $uploaded, ?User $by): RedirectResponse
    {
        try {
            $reader->elements($path)->valid();
        } catch (WxrException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $import = WordPressImport::create([
            'created_by' => $by?->id,
            'status' => WordPressImport::SCANNING,
            'file_name' => mb_substr($name, 0, 255),
            'path' => $path,
            'uploaded' => $uploaded,
        ]);

        return to_route('admin.import.show', $import);
    }

    /**
     * @return list<array{id: int, label: string, fields: list<array{key: string, label: string, type: string}>}>
     */
    private function models(): array
    {
        $models = [];
        $found = SchemaModel::query()->where('status', SchemaModel::ACTIVE)->with('fields')->orderBy('label')->get();

        foreach ($found as $model) {
            if (! Gate::allows(Ability::ENTRIES_CREATE, $model)) {
                continue;
            }

            $fields = [];

            foreach ($model->fields as $field) {
                $fields[] = ['key' => $field->key, 'label' => $field->label, 'type' => $field->type];
            }

            $models[] = ['id' => $model->id, 'label' => $model->label, 'fields' => $fields];
        }

        return $models;
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['import' => $message]);
    }
}
