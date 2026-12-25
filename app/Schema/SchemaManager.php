<?php

namespace App\Schema;

use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Models\SchemaChange;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\Schema\FieldTypes\Core\RelationType;
use App\Schema\Operations\Operation;
use App\Schema\Operations\RenameField;
use App\Schema\Operations\RetypeField;
use App\StarDust\StarDustService;
use App\Webhooks\ChangeLog;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The builder's entry point to the schema layer, for the current site.
 *
 * A save is two steps: preview() lists what would happen, including what
 * touches existing entries, and save() does it. Both run the same diff,
 * so what the builder confirmed is what gets applied.
 */
class SchemaManager
{
    /**
     * Cache lock name prefix, followed by the model id.
     */
    public const SAVE_LOCK = 'schema-save:';

    public function __construct(
        private readonly StarDustService $stardust,
        private readonly SchemaDiff $diff,
        private readonly SchemaApplier $applier,
        private readonly RelationCheck $relations,
        private readonly SchemaGuards $guards,
        private readonly ActivityLog $activity,
        private readonly PortableLinks $links,
    ) {}

    /**
     * Creates a model and its fields. Nothing is written when the schema
     * has errors.
     *
     * $by is who is creating it. A link to a model they can't view entries
     * of is an error, and without one that isn't asked.
     */
    public function createModel(ModelSchema $schema, ?User $by = null): SaveResult
    {
        $this->forgetPurgedModels();

        $empty = new ModelSchema($schema->slug, $schema->label, $schema->icon, $schema->group, $schema->layout);
        $plan = $this->diff->diff($empty, $schema);

        if (($taken = $this->slugProblem($schema->slug)) !== null) {
            $plan = $plan->withError(null, $taken);
        }

        $errors = [...$this->takenIds(null, $schema), ...$this->relations->errors(null, $schema, $by), ...$this->guards->errors(null, $schema)];

        foreach ($errors as $error) {
            $plan = $plan->withError($error['field_uuid'], $error['message']);
        }

        if ($plan->hasErrors()) {
            return new SaveResult(SaveResult::INVALID, null, $plan->toPreview());
        }

        // Get-or-create by name, so a creation that failed after this call
        // adopts the same StarDust model when it is tried again.
        $stardustId = $this->stardust->createModel($schema->slug);

        $model = SchemaModel::create([
            'stardust_model_id' => $stardustId,
            'slug' => $schema->slug,
            'label' => $schema->label,
            'icon' => $schema->icon,
            'group' => $schema->group,
            'layout' => $schema->layout,
        ]);

        if ($schema->hasSelfLinks()) {
            $plan = $this->diff->diff($empty, $schema->withSelfId($model->id));
        }

        if ($plan->isEmpty()) {
            $this->log(ActivityAction::MODEL_CREATED, $model);

            return new SaveResult(SaveResult::DONE, $model, $plan->toPreview());
        }

        // Under the lock, so the new model's builder doesn't take this run
        // for one the server cut off.
        return $this->locked($model, function () use ($model, $plan) {
            $batch = $this->applier->apply($model, $plan->operations);
            $this->log(ActivityAction::MODEL_CREATED, $model, $plan);

            return SaveResult::fromBatch($model, $plan, $batch, $this->applier->changes($batch));
        });
    }

    /**
     * SavePreview: the operations a save would run and what stops it.
     * Writes nothing.
     *
     * $expectedRev is the schema_rev the builder opened. When given, a
     * model saved since then is an error, because diffing an older schema
     * against the stored one would undo that save.
     *
     * $by is who is saving. A link to a model they can't view entries of is
     * an error, and without one that isn't asked.
     *
     * @return array{operations: list<array<string, mixed>>, errors: list<array{field_uuid: ?string, message: string}>}
     */
    public function preview(SchemaModel $model, ModelSchema $desired, ?int $expectedRev = null, ?User $by = null): array
    {
        return $this->plan($model, $desired, $expectedRev, $by)->toPreview();
    }

    /**
     * One save per model at a time, so two that arrive together can't both
     * pass the schema_rev check before either has bumped it.
     */
    public function save(SchemaModel $model, ModelSchema $desired, ?int $expectedRev = null, ?User $by = null): SaveResult
    {
        return $this->telling($model, fn () => $this->locked($model, function () use ($model, $desired, $expectedRev, $by) {
            // A save that finished between loading $model and taking the
            // lock has moved schema_rev on.
            $model->refresh();

            $plan = $this->plan($model, $desired, $expectedRev, $by);

            if ($plan->hasErrors()) {
                return new SaveResult(SaveResult::INVALID, $model, $plan->toPreview());
            }

            if ($plan->isEmpty()) {
                return new SaveResult(SaveResult::UNCHANGED, $model, $plan->toPreview());
            }

            $batch = $this->applier->apply($model, $plan->operations);
            $this->log(ActivityAction::MODEL_UPDATED, $model, $plan);

            return SaveResult::fromBatch($model, $plan, $batch, $this->applier->changes($batch));
        }));
    }

    /**
     * Runs what is left of a failed save, under the same lock as save(),
     * so a retry never overlaps a save of the same model.
     *
     * @throws ModelNotFoundException when the current site has no such batch
     */
    public function retry(string $batch): SaveResult
    {
        $first = $this->applier->changes($batch)->first() ?? throw (new ModelNotFoundException)->setModel(SchemaChange::class, [$batch]);
        $model = SchemaModel::query()->findOrFail($first->model_id);

        return $this->telling($model, fn () => $this->locked($model, function () use ($model, $batch) {
            $this->applier->retry($model, $batch);

            $changes = $this->applier->changes($batch);
            $operations = array_values($changes->map(fn (SchemaChange $change) => Operation::restore($change->op, $change->payload ?? []))->all());

            return SaveResult::fromBatch($model, new DiffResult($operations, []), $batch, $changes);
        }));
    }

    /**
     * Gives up on the model's unfinished save, keeping what was applied.
     * The way out of a save that fails the same way every time.
     */
    public function abandon(SchemaModel $model): SaveResult
    {
        $unfinished = $this->unfinished($model);

        if ($unfinished === null) {
            return new SaveResult(SaveResult::UNCHANGED, $model, (new DiffResult([], []))->toPreview());
        }

        return $this->telling($model, fn () => $this->locked($model, function () use ($model, $unfinished) {
            $this->applier->abandon($model, $unfinished['batch']);

            return new SaveResult(SaveResult::DONE, $model, (new DiffResult([], []))->toPreview());
        }));
    }

    /**
     * The model's save that stopped partway, if there is one: the batch to
     * retry, and the error that stopped it. Saving the model is refused
     * until it finishes (see plan()).
     *
     * A request the server killed leaves no failed operation, only ones
     * still pending or blocked. Those count once no save holds the lock.
     *
     * @return array{batch: string, error: string}|null
     */
    public function unfinished(SchemaModel $model): ?array
    {
        $rows = fn () => SchemaChange::query()->where('model_id', $model->id);
        $failed = $rows()->where('status', SchemaChange::FAILED)->latest('id')->first();

        if ($failed !== null) {
            return ['batch' => (string) $failed->batch, 'error' => (string) $failed->error];
        }

        $stranded = $rows()->whereIn('status', SchemaChange::UNFINISHED)->oldest('id')->first();

        if ($stranded === null) {
            return null;
        }

        // Taking the lock is the test. With the database cache store
        // isLocked() is also true for the expired lock of a killed request.
        $lock = Cache::lock(self::SAVE_LOCK.$model->id, 120);

        if (! $lock->get()) {
            return null;
        }

        $lock->release();

        return ['batch' => (string) $stranded->batch, 'error' => SchemaException::text('The server stopped before the save finished.')];
    }

    /**
     * Whether StarDust holds a rename or a type change that ss_fields doesn't
     * record yet. An entry saved in between would lose that field's value,
     * since the form is built from ss_fields and a save replaces the entry.
     */
    public function outOfStep(SchemaModel $model): bool
    {
        $changes = SchemaChange::query()
            ->where('model_id', $model->id)
            ->whereIn('status', SchemaChange::UNFINISHED)
            ->whereIn('op', ['rename', 'retype'])
            ->get();

        if ($changes->isEmpty()) {
            return false;
        }

        $described = collect($this->stardust->describeModel($model->stardust_model_id)->fields ?? [])->keyBy('fieldId');

        return $changes->contains(function (SchemaChange $change) use ($model, $described) {
            $operation = Operation::restore($change->op, $change->payload ?? []);
            $field = $model->fields()->find($change->field_id);

            return match (true) {
                $field === null => false,
                $operation instanceof RenameField => $described->get($operation->stardustFieldId)?->name === $operation->to
                    && $field->key !== $operation->to,
                $operation instanceof RetypeField => $described->get($operation->stardustFieldId)?->declaredType === $operation->toDeclared
                    && ($field->type !== $operation->type || $field->settings != $operation->settings),
                default => false,
            };
        });
    }

    /**
     * Runs $work, and tells the webhooks when it changed what anyone reads of
     * a public model: its names, or its fields.
     *
     * @param  Closure(): SaveResult  $work
     */
    private function telling(SchemaModel $model, Closure $work): SaveResult
    {
        if (app(PublicAccess::class)->forModel($model) === null) {
            return $work();
        }

        $before = $this->publicShape($model->refresh());

        try {
            return $work();
        } finally {
            if ($this->publicShape($model->refresh()) !== $before) {
                app(ChangeLog::class)->schema($model);
            }
        }
    }

    /**
     * @return array<int, mixed>
     */
    private function publicShape(SchemaModel $model): array
    {
        return [
            $model->slug,
            $model->label,
            $model->fields()->orderBy('id')->get()
                ->map(fn (SchemaField $field) => [$field->id, $field->key, $field->label, $field->type, $field->settings])
                ->all(),
        ];
    }

    /**
     * Runs $work while holding the model's save lock, or reports that
     * another save holds it.
     *
     * @param  Closure(): SaveResult  $work
     */
    private function locked(SchemaModel $model, Closure $work): SaveResult
    {
        $lock = Cache::lock(self::SAVE_LOCK.$model->id, 120);

        if (! $lock->get()) {
            $busy = new DiffResult([], [['field_uuid' => null, 'message' => SchemaException::text('Another save of this model is running. Try again in a moment.')]]);

            return new SaveResult(SaveResult::INVALID, $model, $busy->toPreview());
        }

        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /**
     * The builder's badge for every field: uuid => ready, indexing,
     * renaming, retyping, deleting or waiting.
     *
     * "waiting" means an operation of the field's last save has not been
     * applied (it failed, is blocked, or is still running). The StarDust
     * states come from StarDustService::fieldStates().
     *
     * @return array<string, 'ready'|'indexing'|'renaming'|'retyping'|'deleting'|'waiting'>
     */
    public function states(SchemaModel $model): array
    {
        $fields = $model->fields()->get();

        if ($model->isDeleting()) {
            return $fields->mapWithKeys(fn ($field) => [$field->id => 'deleting'])->all();
        }

        $stardust = $this->stardust->fieldStates($model->stardust_model_id);
        $unfinished = SchemaChange::query()
            ->where('model_id', $model->id)
            ->whereIn('status', SchemaChange::UNFINISHED)
            ->whereNotNull('field_id')
            ->pluck('field_id')
            ->flip();

        $states = [];
        foreach ($fields as $field) {
            $state = $stardust[$field->stardust_field_id]['state'] ?? 'waiting';

            $states[$field->id] = in_array($state, ['ready', 'indexing'], true) && $unfinished->has($field->id)
                ? 'waiting'
                : $state;
        }

        foreach ($unfinished->keys() as $uuid) {
            $states[$uuid] ??= 'waiting';
        }

        return $states;
    }

    /**
     * Deletes a model and, in the background, every entry in it. The
     * ss_models row stays, as "deleting", until StarDust has purged the
     * entries and released the slug.
     *
     * @throws SchemaException when StarDust refuses, e.g. a field is still
     *                         being renamed, or when another model's relation
     *                         field links to this one
     */
    public function deleteModel(SchemaModel $model): void
    {
        $links = $this->linksTo($model);

        if ($links !== []) {
            throw new SchemaException(SchemaException::text('Other models link to this one: :list. Remove those fields first.', ['list' => implode(', ', array_slice($links, 0, 3))]));
        }

        if ($model->isDeleting()) {
            throw new SchemaException(SchemaException::text('This model is already being deleted.'));
        }

        if (($problem = $this->guards->deleteProblem($model)) !== null) {
            throw new SchemaException(SchemaException::text($problem));
        }

        // Asked first, since a model being deleted counts as private.
        $wasPublic = app(PublicAccess::class)->forModel($model) !== null;

        try {
            $this->stardust->deleteModel($model->stardust_model_id);
        } catch (Throwable $e) {
            throw new SchemaException(SchemaException::describe($e), previous: $e);
        }

        DB::transaction(function () use ($model) {
            $model->fields()->delete();
            $model->update(['status' => SchemaModel::DELETING]);
        });

        $this->log(ActivityAction::MODEL_DELETED, $model);

        if ($wasPublic) {
            app(ChangeLog::class)->publicAccess($model, false);
        }
    }

    /**
     * Drops the rows of deleted models StarDust has finished purging, so
     * their slugs can be used again.
     */
    public function forgetPurgedModels(): void
    {
        SchemaModel::query()->where('status', SchemaModel::DELETING)->get()
            ->filter(fn (SchemaModel $model) => $this->stardust->modelPurged($model->stardust_model_id))
            ->each(fn (SchemaModel $model) => $model->delete());
    }

    /**
     * ModelSchemaJson, the export format.
     *
     * @return array<string, mixed>
     */
    public function export(SchemaModel $model): array
    {
        return ModelSchema::fromModel($model)->toJson();
    }

    /**
     * The export as a file to take elsewhere, where the ids of a link mean
     * nothing. $by is who is exporting it.
     *
     * @return array<string, mixed>
     */
    public function exportFile(SchemaModel $model, ?User $by = null): array
    {
        return $this->links->named(ModelSchema::fromModel($model), $model, $by)->toJson();
    }

    /**
     * Creates a model from export JSON. Fields get new UUIDs, because field
     * ids are global and the source may be this very install. $by is who is
     * importing it, as for createModel().
     *
     * A link to a model this site doesn't have stops the import, unless
     * $leaveOutMissing asks for the model without those fields. Two models
     * that link to each other need that for whichever comes first.
     *
     * @param  array<array-key, mixed>|string  $json
     *
     * @throws InvalidSchemaException
     */
    public function import(array|string $json, ?string $slug = null, ?string $label = null, ?User $by = null, bool $leaveOutMissing = false): SaveResult
    {
        ['schema' => $schema, 'missing' => $missing] = $this->links->resolve(ModelSchema::fromJson($json), $by);

        if ($missing !== [] && ! $leaveOutMissing) {
            $errors = [];
            foreach ($missing as $uuid => $link) {
                $errors[] = ['field_uuid' => $uuid, 'message' => $link['message']];
            }

            return new SaveResult(SaveResult::INVALID, null, (new DiffResult([], $errors))->toPreview());
        }

        $schema = $schema->withFields(array_values(array_filter($schema->fields, fn (FieldSpec $field) => ! isset($missing[$field->uuid]))));
        $schema = $schema->withFreshUuids();
        $schema = $slug === null ? $schema : $schema->withSlug($slug);
        $schema = $label === null ? $schema : $schema->withLabel($label);

        return $this->createModel($schema, $by)->leavingOut(array_column($missing, 'name'));
    }

    /**
     * Copies a model's fields into a new model under a new slug and label.
     * Fields get new UUIDs, the same as import(), and $by is who is copying
     * it.
     *
     * @throws SchemaException when the source model is being deleted
     */
    public function duplicate(SchemaModel $source, string $slug, string $label, ?User $by = null): SaveResult
    {
        if ($source->isDeleting()) {
            throw new SchemaException(SchemaException::text('This model is being deleted.'));
        }

        $schema = ModelSchema::fromModel($source)->withFreshUuids()->withSlug($slug)->withLabel($label);

        return $this->createModel($schema, $by);
    }

    /**
     * The relation fields of other models that link to this one, each as
     * "Posts through Author". A model's link to itself doesn't count, since
     * it goes with the model.
     *
     * @return list<string>
     */
    private function linksTo(SchemaModel $model): array
    {
        $fields = SchemaField::query()
            ->where('type', 'relation')
            ->where('model_id', '!=', $model->id)
            ->orderBy('model_id')
            ->orderBy('position')
            ->orderBy('key')
            ->get()
            ->filter(fn (SchemaField $field) => RelationType::target($field->settings)['model'] === $model->id);

        if ($fields->isEmpty()) {
            return [];
        }

        $labels = SchemaModel::query()->whereIn('id', $fields->pluck('model_id')->unique())->pluck('label', 'id');

        return array_values($fields
            ->map(fn (SchemaField $field) => ($labels[$field->model_id] ?? 'Another model')." through {$field->label}")
            ->all());
    }

    private function plan(SchemaModel $model, ModelSchema $desired, ?int $expectedRev = null, ?User $by = null): DiffResult
    {
        if ($model->isDeleting()) {
            return new DiffResult([], [['field_uuid' => null, 'message' => SchemaException::text('This model is being deleted.')]]);
        }

        if ($expectedRev !== null && $expectedRev !== $model->schema_rev) {
            return new DiffResult([], [['field_uuid' => null, 'message' => SchemaException::text('This model was saved in another tab or by someone else after you opened it. Copy anything you need from the JSON tab, then reload the page to see the latest version.')]]);
        }

        $unfinished = SchemaChange::query()
            ->where('model_id', $model->id)
            // save() holds the lock here, so a pending row is a leftover.
            ->whereIn('status', SchemaChange::UNFINISHED)
            ->exists();

        if ($unfinished) {
            return new DiffResult([], [['field_uuid' => null, 'message' => SchemaException::text('The last save of this model did not finish. Retry it before saving again.')]]);
        }

        $fields = $model->fields()->get();
        $stardust = $this->stardust->fieldStates($model->stardust_model_id);

        $heldKeys = [];
        foreach ($stardust as $field) {
            if ($field['state'] === 'deleting') {
                $heldKeys[] = $field['name'];
            }

            if ($field['previous_name'] !== null) {
                $heldKeys[] = $field['previous_name'];
            }
        }

        $plan = $this->diff->diff(
            ModelSchema::fromModel($model),
            $desired,
            $fields->mapWithKeys(fn ($field) => [$field->id => (int) $field->stardust_field_id])->all(),
            $this->states($model),
            $heldKeys,
        );

        if ($desired->slug !== $model->slug && ($taken = $this->slugProblem($desired->slug)) !== null) {
            $plan = $plan->withError(null, $taken);
        }

        $errors = [...$this->takenIds($model, $desired), ...$this->relations->errors($model, $desired, $by), ...$this->guards->errors($model, $desired)];

        foreach ($errors as $error) {
            $plan = $plan->withError($error['field_uuid'], $error['message']);
        }

        return $plan;
    }

    /**
     * Notes a change to a model in the activity log, with what each
     * operation did. A save that stopped partway is noted too, since part
     * of it applied.
     */
    private function log(string $action, SchemaModel $model, ?DiffResult $plan = null): void
    {
        $changes = array_column($plan?->toPreview()['operations'] ?? [], 'summary');

        // A first save of a large model would otherwise fill the row.
        if (count($changes) > 20) {
            $changes = [...array_slice($changes, 0, 20), 'and '.(count($changes) - 20).' more'];
        }

        $this->activity->record($action, $model, $changes === [] ? [] : ['changes' => $changes]);
    }

    /**
     * The fields whose id another model already holds, on this site or
     * another. A field id is unique across the install, so saving one
     * would fail after StarDust had taken the field.
     *
     * @return list<array{field_uuid: string, message: string}>
     */
    private function takenIds(?SchemaModel $model, ModelSchema $desired): array
    {
        $taken = SchemaField::withoutGlobalScopes()
            ->whereIn('id', array_map(fn (FieldSpec $field) => $field->uuid, $desired->fields))
            ->when($model !== null, fn ($query) => $query->where('model_id', '!=', $model->id))
            ->pluck('id')
            ->flip();

        $errors = [];
        foreach ($desired->fields as $field) {
            if ($taken->has($field->uuid)) {
                $errors[] = ['field_uuid' => $field->uuid, 'message' => SchemaException::text('":label" has the id of a field in another model. Remove its uuid line in the JSON tab to add it as a new field.', ['label' => $field->label])];
            }
        }

        return $errors;
    }

    public function slugProblem(string $slug): ?string
    {
        $existing = SchemaModel::query()->where('slug', $slug)->first();

        return match (true) {
            $existing === null => null,
            $existing->isDeleting() => SchemaException::text('A deleted model still holds the address name :slug while its entries are removed. Use it again once that finishes.', ['slug' => $slug]),
            default => SchemaException::text('Another model already uses the address name :slug.', ['slug' => $slug]),
        };
    }
}
