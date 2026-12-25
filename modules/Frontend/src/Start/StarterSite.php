<?php

namespace Modules\Frontend\Start;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Entries\CheckedWrites;
use App\Entries\EntryChecks;
use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SchemaManager;
use App\Sites\CurrentSite;
use App\StarDust\StarDustService;
use App\StarDust\TickRunner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\FrontendSettings;

/**
 * A small website made in one go on a site that has no models: Pages with a
 * home page and two drafts, and News with a list. A search field takes the
 * background work a while to prepare, so it is made in rounds. What a round
 * made is noted in the site's settings at once, and the next one carries on
 * from there without making anything twice.
 */
final class StarterSite
{
    /** What it takes to make one, since it does all of these for the person. */
    public const ABILITIES = [
        Ability::MODELS_CREATE,
        Ability::PUBLIC_ACCESS_UPDATE,
        'frontend.update',
        Ability::ENTRIES_CREATE,
        Ability::ENTRIES_PUBLISH,
    ];

    public function __construct(
        private readonly CurrentSite $site,
        private readonly SiteAccess $access,
        private readonly SchemaManager $schema,
        private readonly EntryManager $entries,
        private readonly EntryChecks $checks,
        private readonly CheckedWrites $writes,
        private readonly StarDustService $stardust,
        private readonly TickRunner $ticks,
        private readonly PublicAccess $public,
        private readonly FrontendSettings $settings,
        private readonly ActivityLog $activity,
    ) {}

    public function allows(User $user): bool
    {
        foreach (self::ABILITIES as $ability) {
            if (! $this->access->allows($user, $ability)) {
                return false;
            }
        }

        return true;
    }

    /**
     * "offer" on a site with no models, "none" on one that was built by hand,
     * else "working", "done" or "closed".
     */
    public function state(): string
    {
        $state = $this->stored()['state'] ?? null;

        if (is_string($state)) {
            return $state;
        }

        // A model being deleted counts too, since its name is still taken.
        return SchemaModel::query()->exists() ? 'none' : 'offer';
    }

    /**
     * Does one round, unless another request is doing one.
     *
     * @throws StarterSiteFailed
     */
    public function advance(User $user): void
    {
        Cache::lock('frontend.start.'.$this->site->tenantId(), 60)->get(function () use ($user) {
            if (in_array($this->state(), ['offer', 'working'], true)) {
                $this->round($user);
            }
        });
    }

    /**
     * Puts the box on the dashboard away for good, once it is made or when a
     * run that keeps failing is given up.
     */
    public function close(): void
    {
        if (in_array($this->state(), ['working', 'done'], true)) {
            $this->store([...$this->stored(), 'state' => 'closed']);
        }
    }

    /**
     * Where to go once it is made. A link whose model or entry has gone since
     * is left out.
     *
     * @return array{site_url: string, contact_url?: string, news_url?: string}
     */
    public function links(): array
    {
        $stored = $this->stored();
        $pages = SchemaModel::query()->find($stored['pages'] ?? null);
        $news = SchemaModel::query()->find($stored['news'] ?? null);
        $contact = $stored['entries']['contact'] ?? null;

        return [
            'site_url' => url('/'),
            ...($pages === null || $contact === null ? [] : ['contact_url' => route('admin.models.entries.edit', [$pages, $contact], false)]),
            ...($news === null ? [] : ['news_url' => route('admin.models.entries.create', [$news], false)]),
        ];
    }

    /**
     * The model the starter made for pages, or null when it has gone.
     */
    public function pagesModel(): ?SchemaModel
    {
        return SchemaModel::query()->find($this->stored()['pages'] ?? null);
    }

    /**
     * The id of the home, about or contact page the starter made.
     */
    public function entryId(string $name): ?int
    {
        return $this->stored()['entries'][$name] ?? null;
    }

    private function round(User $user): void
    {
        $this->store([...$this->stored(), 'state' => 'working']);

        $models = [];

        foreach (['pages' => $this->pages(...), 'news' => $this->news(...)] as $name => $shape) {
            $id = $this->stored()[$name] ?? $this->make($name, $shape(), $user);
            $model = SchemaModel::query()->find($id);

            // Someone deleted it in the meantime, so they don't want this.
            if ($model === null || $model->isDeleting()) {
                $this->store([...$this->stored(), 'state' => 'closed']);

                return;
            }

            $this->finish($model, $shape(), $user);
            $models[$name] = $model;
        }

        // An entry written before its model's search fields are ready would
        // race the work that prepares them, so nothing is written until then.
        if (! $this->ready($models['pages']) || ! $this->ready($models['news'])) {
            // The server profile has daemons that do this work by themselves.
            if (config('stardust.profile') !== 'server') {
                $this->ticks->run('manual', 10);
            }

            return;
        }

        $this->publish($models['pages'], $models['news']);
        $this->write($models['pages'], $user);

        $this->store([...$this->stored(), 'state' => 'done']);
        $this->activity->record(ActivityAction::SITE_UPDATED, null, ['starter' => true]);
    }

    /**
     * Makes a model and notes its id. The name is noted first, so a round
     * after one that was cut off knows the model it finds is the starter's own.
     */
    private function make(string $name, ModelSchema $schema, User $user): int
    {
        $model = null;
        $result = null;

        if (($this->stored()['making'] ?? null) === $name) {
            $model = SchemaModel::query()->where('slug', $name)->first();
        } else {
            $this->schema->forgetPurgedModels();

            // A model somebody made by hand is left alone.
            if (($taken = $this->schema->slugProblem($name)) !== null) {
                throw new StarterSiteFailed($taken);
            }

            $this->store([...$this->stored(), 'making' => $name]);
        }

        if ($model === null) {
            $result = $this->schema->createModel($schema, $user);
            $model = $result->model;
        }

        // A model whose fields failed is still noted, so they are tried again.
        $stored = $this->stored();
        unset($stored['making']);
        $this->store($model === null ? $stored : [...$stored, $name => $model->id]);

        if ($model === null || ($result !== null && ! $result->succeeded())) {
            throw new StarterSiteFailed((string) $result?->error());
        }

        return $model->id;
    }

    /**
     * Adds the fields a model is still without, when a save of them failed or
     * the host stopped the request before it was done.
     */
    private function finish(SchemaModel $model, ModelSchema $schema, User $user): void
    {
        $unfinished = $this->schema->unfinished($model);

        $result = match (true) {
            $unfinished !== null => $this->schema->retry($unfinished['batch']),
            $model->fields()->doesntExist() => $this->schema->save($model, $schema, by: $user),
            default => null,
        };

        if ($result !== null) {
            if (! $result->succeeded()) {
                throw new StarterSiteFailed((string) $result->error());
            }

            $model->refresh();
        }
    }

    private function ready(SchemaModel $model): bool
    {
        $described = $this->stardust->describeModel($model->stardust_model_id);

        foreach ($model->fields as $field) {
            if ($field->filterable && ! ($described?->field($field->key)->isIndexed ?? false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Makes both models public, gives each its address and puts the contact form on
     * the Contact page.
     */
    private function publish(SchemaModel $pages, SchemaModel $news): void
    {
        foreach ([$pages, $news] as $model) {
            $this->public->put(new PublicModel($model->id, $this->field($model, 'published')));
        }

        $this->settings->save([
            (new FrontendRoute($pages->id, '', $this->field($pages, 'address'), $this->field($pages, 'title'), false, 'home', $this->word('Pages'), menuField: $this->field($pages, 'in_menu')))->toArray(),
            (new FrontendRoute($news->id, $this->address('News'), $this->field($news, 'address'), $this->field($news, 'title'), true, null, $this->word('News'), $news->fields->firstWhere('key', 'summary')?->id, $news->fields->firstWhere('key', 'picture')?->id))->toArray(),
            // The Contact page, once published, has the form. Messages are only listed
            // in the admin until someone says where to email them.
        ], ['contact' => [...$this->settings->contact(), 'page' => $this->address('Contact')]]);
    }

    /**
     * The home page is online. About and Contact stay drafts, since only the
     * owner knows what they should say.
     */
    private function write(SchemaModel $pages, User $user): void
    {
        $blocks = $pages->fields->firstWhere('key', 'body')?->type === 'blocks';
        $welcome = $this->word('Welcome to :name', ['name' => $this->site->get()->name]);

        foreach ([
            'home' => ['address' => 'home', 'title' => 'Welcome', 'body' => $blocks ? [['type' => 'hero', 'data' => ['title' => $welcome]]] : '<p>'.e($welcome).'.</p>', 'published' => true, 'in_menu' => false],
            'about' => ['address' => $this->address('About'), 'title' => 'About', 'body' => $this->text('Say who you are and what you do.', $blocks), 'published' => false, 'in_menu' => true],
            'contact' => ['address' => $this->address('Contact'), 'title' => 'Contact', 'body' => $this->text('Say how people can reach you.', $blocks), 'published' => false, 'in_menu' => true],
        ] as $name => $row) {
            $stored = $this->stored();

            if (isset($stored['entries'][$name])) {
                continue;
            }

            $row['title'] = $this->word($row['title']);
            Validator::make($row, $this->entries->rulesFor($pages))->validate();
            $fields = $this->entries->normalizeFields($pages, $row);

            $id = $this->writes->run($pages, function () use ($pages, $fields, $user) {
                $problems = $this->checks->problems($pages, $fields, null, $user);

                if ($problems !== []) {
                    throw new StarterSiteFailed(implode(' ', array_merge(...array_values($problems))));
                }

                return $this->entries->create($pages, $fields, $user->id);
            });

            $this->store([...$stored, 'entries' => [...($stored['entries'] ?? []), $name => $id]]);
        }
    }

    /**
     * What visitors read is written in the site's language, where the module
     * has it. The models and their fields are named in English, as the admin is.
     *
     * @param  array<string, string>  $replace
     */
    private function word(string $text, array $replace = []): string
    {
        return (string) __($text, $replace, $this->site->get()->locale ?: config()->string('app.locale'));
    }

    /**
     * A page of one sentence. A run that began before pages were made of
     * blocks has a field for rich text.
     *
     * @return string|list<array{type: string, data: array<string, string>}>
     */
    private function text(string $sentence, bool $blocks): string|array
    {
        $html = '<p>'.e($this->word($sentence)).'</p>';

        return $blocks ? [['type' => 'text', 'data' => ['body' => $html]]] : $html;
    }

    /**
     * The part of an address that a page's title gives.
     */
    private function address(string $title): string
    {
        return Str::slug($this->word($title));
    }

    private function pages(): ModelSchema
    {
        [$title, $address] = $this->naming();

        return new ModelSchema('pages', 'Pages', group: 'Website', fields: [
            $title,
            $address,
            $this->spec('body', 'Content', 'blocks'),
            $this->published(),
            $this->spec('in_menu', 'In the menu', 'checkbox', filterable: true),
        ]);
    }

    private function news(): ModelSchema
    {
        [$title, $address] = $this->naming();

        return new ModelSchema('news', 'News', group: 'Website', fields: [
            $title,
            $address,
            $this->spec('summary', 'Summary', 'textarea', helper: 'One or two sentences for the list.'),
            $this->spec('picture', 'Picture', 'file', settings: ['accept' => ['image/*']]),
            $this->spec('body', 'Body', 'rich_text'),
            $this->published(),
        ]);
    }

    /**
     * The title, and the address that fills itself in from it.
     *
     * @return array{FieldSpec, FieldSpec}
     */
    private function naming(): array
    {
        $title = $this->spec('title', 'Title', 'text', required: true, filterable: true, shownInList: true);

        return [$title, $this->spec('address', 'Address', 'text', required: true, filterable: true, shownInList: true, helper: "The last part of the page's address, such as about.", settings: ['fill_from' => $title->uuid])];
    }

    private function published(): FieldSpec
    {
        return $this->spec('published', 'Published', 'checkbox', filterable: true, shownInList: true, helper: 'Tick it to put the page online.');
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function spec(string $key, string $label, string $type, array $settings = [], bool $required = false, bool $filterable = false, bool $shownInList = false, ?string $helper = null): FieldSpec
    {
        return new FieldSpec((string) Str::uuid(), $key, $label, $type, $settings, required: $required, filterable: $filterable, shownInList: $shownInList, helper: $helper);
    }

    private function field(SchemaModel $model, string $key): string
    {
        /** @var SchemaField|null $field */
        $field = $model->fields->firstWhere('key', $key);

        return $field->id ?? throw new StarterSiteFailed("The field \"{$key}\" of {$model->label} has gone.");
    }

    /**
     * @return array{state?: string, making?: string, pages?: int, news?: int, entries?: array<string, int>}
     */
    private function stored(): array
    {
        $start = $this->site->get()->settings['frontend']['start'] ?? [];

        return is_array($start) ? $start : [];
    }

    /**
     * @param  array<string, mixed>  $start
     */
    private function store(array $start): void
    {
        $this->site->changeSettings(function (array $settings) use ($start) {
            $frontend = is_array($settings['frontend'] ?? null) ? $settings['frontend'] : [];

            return [...$settings, 'frontend' => [...$frontend, 'start' => $start]];
        });
    }
}
