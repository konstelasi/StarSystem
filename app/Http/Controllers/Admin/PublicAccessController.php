<?php

namespace App\Http\Controllers\Admin;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Http\Controllers\Controller;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Which models anyone may read without signing in, and the checkbox that
 * publishes each one's entries. Every model is saved on its own.
 */
class PublicAccessController extends Controller
{
    public function __construct(
        private readonly PublicAccess $public,
        private readonly SiteAccess $access,
        private readonly ActivityLog $activity,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $models = SchemaModel::query()->with('fields')->where('status', SchemaModel::ACTIVE)->orderBy('label')->get();

        $public = collect($this->public->models())->keyBy(fn (PublicModel $row) => $row->modelId);
        $lost = $this->public->lost();

        return Inertia::render('admin/public-access/Index', [
            'models' => $models->map(fn (SchemaModel $model) => [
                'id' => $model->id,
                'label' => $model->label,
                'public' => $public->has($model->id),
                'published_field' => $public->get($model->id)?->publishedField,
                // Why a model that was made public is private all the same.
                'problem' => $lost[$model->id] ?? null,
                // Everyone gets all of these, so the page names them before it asks.
                'fields' => $model->fields->pluck('label')->all(),
                'checkboxes' => $model->fields->where('type', 'checkbox')->map(fn (SchemaField $field) => [
                    'uuid' => $field->id,
                    'label' => $field->label,
                    'problem' => $this->public->problems(new PublicModel($model->id, $field->id))[0] ?? null,
                ])->values()->all(),
                'may_open' => $this->mayOpen($user, $model),
            ])->values(),
            'editable' => $user->can(Ability::PUBLIC_ACCESS_UPDATE),
        ]);
    }

    /**
     * Makes the model public, or changes which checkbox publishes its
     * entries. Either can show entries to everyone, so it also takes the
     * right to view the model's entries. Nobody gives away what they can't
     * see themselves.
     */
    public function update(Request $request, SchemaModel $model): RedirectResponse
    {
        $request->validate(['published_field' => ['present', 'nullable', 'string']]);

        /** @var User $user */
        $user = $request->user();

        if (! $this->mayOpen($user, $model)) {
            throw ValidationException::withMessages(['published_field' => "You need View entries on {$model->label} to make it public."]);
        }

        $row = PublicModel::fromArray(['model_id' => $model->id, 'published_field' => $request->input('published_field')]);
        $problems = $this->public->problems($row);

        if ($problems !== []) {
            throw ValidationException::withMessages(['published_field' => $problems[0]]);
        }

        $before = $this->public->forModel($model);

        if ($before === null || $before->publishedField !== $row->publishedField) {
            $this->public->put($row);

            $box = $row->publishedField === null ? null : $model->fields->firstWhere('id', $row->publishedField)?->label;
            $this->activity->record(
                $before === null ? ActivityAction::MODEL_MADE_PUBLIC : ActivityAction::PUBLISHED_BOX_CHANGED,
                $model->label,
                ['published_box' => $box],
            );
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $before === null ? "{$model->label} is public." : 'Public access saved.']);

        return to_route('admin.public-access.index');
    }

    /**
     * Makes the model private at once, whatever else this account can't do,
     * so a mistake can always be stopped.
     */
    public function destroy(SchemaModel $model): RedirectResponse
    {
        if ($this->public->forModel($model) !== null) {
            $this->activity->record(ActivityAction::MODEL_MADE_PRIVATE, $model->label);
        }

        // Also when it was private because its checkbox is gone, which clears the leftover.
        $this->public->forget($model->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$model->label} is private."]);

        return to_route('admin.public-access.index');
    }

    private function mayOpen(User $user, SchemaModel $model): bool
    {
        return $this->access->allows($user, Ability::ENTRIES_VIEW, $model->id);
    }
}
