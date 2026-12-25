<?php

namespace Modules\Frontend\Http;

use App\Access\Ability;
use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Http\Controllers\Controller;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\PublicAccess\PublishRule;
use App\Sites\CurrentSite;
use App\StarDust\StarDustService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\ThemeManager;

/**
 * How the site looks and what it shows: the theme, and the address table.
 * Giving a model an address here makes it public, and taking its address away
 * makes it private again, for an account that may do that on the Public
 * access page.
 */
class SiteController extends Controller
{
    public function __construct(
        private readonly ThemeManager $themes,
        private readonly FrontendSettings $settings,
        private readonly PublicAccess $public,
        private readonly PublishRule $publishing,
        private readonly CurrentSite $site,
        private readonly StarDustService $stardust,
        private readonly ActivityLog $activity,
    ) {}

    public function index(Request $request): Response
    {
        $site = $this->site->get();

        return Inertia::render('admin/site/Index', [
            'themes' => collect($this->themes->installed())->map(fn ($theme, $folder) => [
                'name' => $folder,
                'title' => $theme->manifest->name,
                'version' => $theme->manifest->version,
                'description' => $theme->manifest->description,
                'author' => $theme->manifest->author,
            ])->values(),
            'broken' => collect($this->themes->problems())->map(fn ($message, $folder) => ['folder' => $folder, 'message' => $message])->values(),
            'theme' => $site->theme !== null && $this->themes->find($site->theme) !== null ? $site->theme : null,
            'defaultTheme' => config()->string('starsystem.themes.default'),
            'routes' => $this->rows(),
            'models' => $this->models(),
            'editable' => $request->user()?->can('site.update') ?? false,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'theme' => ['nullable', 'string', 'max:64'],
            'routes' => ['present', 'array', 'max:50'],
            'routes.*' => ['array'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $site = $this->site->get();
        $theme = $request->string('theme')->toString();
        $rows = $request->array('routes');
        $errors = [];

        if ($theme !== '' && $this->themes->find($theme) === null) {
            $errors['theme'] = 'Pick one of the installed themes.';
        }

        $problems = $this->settings->problems($rows);
        $public = array_map(fn (array $row) => PublicModel::fromArray($row), array_values($rows));

        foreach ($public as $position => $model) {
            // A row without a model has one thing wrong with it, already said.
            $access = $model->modelId === 0 ? [] : $this->public->problems($model);

            if ($access === [] && $model->modelId !== 0 && ! $this->mayPublish($user, $model)) {
                $access = ['To publish it like this you need to be able to change public access and to view and publish the entries of this model.'];
            }

            $messages = array_unique([...$problems[$position] ?? [], ...$access]);

            if ($messages !== []) {
                $errors["routes.{$position}"] = implode(' ', $messages);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $before = ['theme' => $site->theme, 'addresses' => $this->rows()];

        $site->update(['theme' => $theme === '' ? null : $theme]);
        $this->settings->save($rows);

        foreach ($public as $model) {
            $this->public->put($model);
        }

        if ($user->can(Ability::PUBLIC_ACCESS_UPDATE)) {
            foreach (array_diff(array_column($before['addresses'], 'model_id'), array_column($public, 'modelId')) as $id) {
                $this->public->forget($id);
            }
        }

        $after = $this->rows();

        $changes = [
            ...($before['theme'] === $site->theme ? [] : ['theme' => $site->theme ?? config()->string('starsystem.themes.default')]),
            ...($before['addresses'] === $after ? [] : ['addresses' => array_map(fn (array $route) => '/'.$route['path'], $after)]),
        ];

        if ($changes !== []) {
            $this->activity->record(ActivityAction::SITE_UPDATED, null, $changes);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Site saved.']);

        return to_route('admin.site.index');
    }

    /**
     * Whether the account may have the model public in this way. Keeping it
     * as it is gives nothing new away, so anyone who may save the page can.
     */
    private function mayPublish(User $user, PublicModel $model): bool
    {
        $now = $this->public->forModel($model->modelId);

        return ($now !== null && $now->publishedField === $model->publishedField)
            || ($user->can(Ability::PUBLIC_ACCESS_UPDATE) && $this->publishing->mayOpen($user, $model->modelId));
    }

    /**
     * The address table, each row with the checkbox that publishes the
     * model's entries, which the page edits in one place.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        $published = array_column(array_map(fn (PublicModel $model) => $model->toArray(), $this->public->models()), 'published_field', 'model_id');

        return array_map(fn (FrontendRoute $route) => [...$route->toArray(), 'published_field' => $published[$route->modelId] ?? null], $this->settings->routes());
    }

    /**
     * The site's models with the fields a row can use, and whether each
     * field is indexed yet, which a row needs before it can be saved.
     *
     * @return array<int, array<string, mixed>>
     */
    private function models(): array
    {
        $models = SchemaModel::query()->where('status', SchemaModel::ACTIVE)->orderBy('label')->get();
        $fields = SchemaField::query()->whereIn('model_id', $models->pluck('id'))->orderBy('position')->get()->groupBy('model_id');

        return $models->map(function (SchemaModel $model) use ($fields) {
            $described = $this->stardust->describeModel($model->stardust_model_id);

            return [
                'id' => $model->id,
                'label' => $model->label,
                'slug' => $model->slug,
                'fields' => ($fields[$model->id] ?? collect())->map(fn (SchemaField $field) => [
                    'uuid' => $field->id,
                    'label' => $field->label,
                    'type' => $field->type,
                    'filterable' => $field->filterable,
                    'required' => $field->required,
                    'indexed' => $described?->field($field->key)->isIndexed ?? false,
                ])->values()->all(),
            ];
        })->values()->all();
    }
}
