<?php

namespace Modules\Frontend;

use App\Http\AddressConflicts;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Sites\CurrentSite;
use App\StarDust\StarDustService;
use StarDust\Schema\ModelDescription;

/**
 * At which address the site shows each of its public models: the address
 * table, kept in the current site's settings under `frontend.routes`. Which
 * models are public is PublicAccess's to say.
 *
 * It sits in the settings, and not on each model, so copying or importing a
 * model never carries an address with it and two models can't fight for one.
 * A row names its model and fields by id, and a row whose field has since
 * gone, or whose model is not public any more, is left out when read. What the
 * site tells search engines about itself is kept beside the table.
 */
class FrontendSettings
{
    /** The longest address, in characters. */
    public const MOST_PATH = 64;

    /** How the order of the menu names a line, such as "page:12" or "list:3". */
    public const MENU_KEY_PATTERN = '/^(page|list):[A-Za-z0-9-]{1,64}$/D';

    /** Field types that can name an entry on a page. */
    public const TITLE_TYPES = ['text', 'textarea', 'email', 'url'];

    /** The shape of an address and of an entry's slug: words joined by single hyphens. */
    public const ADDRESS_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** Field types that can describe an entry. */
    public const DESCRIPTION_TYPES = ['text', 'textarea', 'rich_text'];

    /** Field types a list can be put in order by. */
    public const ORDER_TYPES = ['datetime', 'number', 'range', 'text'];

    /** The longest description of the site, in characters. */
    public const MOST_DESCRIPTION = 300;

    private const MOST_LABEL = 100;

    public function __construct(
        private readonly CurrentSite $site,
        private readonly StarDustService $stardust,
        private readonly AddressConflicts $conflicts,
        private readonly PublicAccess $public,
    ) {}

    /**
     * The rows that still work, in the order they were saved.
     *
     * @return list<FrontendRoute>
     */
    public function routes(): array
    {
        $routes = array_map(FrontendRoute::fromArray(...), $this->stored());

        if ($routes === []) {
            return [];
        }

        $ids = array_values(array_unique(array_map(fn (FrontendRoute $route) => $route->modelId, $routes)));
        $public = array_map(fn (PublicModel $model) => $model->modelId, $this->public->models());
        $fields = $this->fieldsByModel($ids);

        $working = array_filter($routes, function (FrontendRoute $route) use ($public, $fields) {
            $has = fn (string $uuid) => isset($fields[$route->modelId][$uuid]);

            return in_array($route->modelId, $public, true) && $has($route->slugField) && $has($route->titleField);
        });

        return $this->withFittingFields(array_values($working), $fields);
    }

    /**
     * What the site says about itself to search engines, on its home page and
     * to AI assistants. Empty when nobody has written it.
     */
    public function description(): string
    {
        $text = $this->saved()['description'] ?? '';

        return is_string($text) ? $text : '';
    }

    /**
     * Whether the site offers its pages to AI assistants as Markdown, which it
     * does until someone switches that off.
     */
    public function offersMarkdown(): bool
    {
        return ($this->saved()['assistants'] ?? true) !== false;
    }

    /**
     * Whether search engines may list the site, which they may until someone
     * switches that off.
     */
    public function inSearch(): bool
    {
        return ($this->saved()['search'] ?? true) !== false;
    }

    /**
     * The lines of the menu in the order chosen for them, Home left out. Empty
     * when nobody has chosen one.
     *
     * @return list<string>
     */
    public function menu(): array
    {
        $keys = $this->saved()['menu'] ?? [];

        return is_array($keys)
            ? array_values(array_filter($keys, fn ($key) => is_string($key) && preg_match(self::MENU_KEY_PATTERN, $key) === 1))
            : [];
    }

    /**
     * The contact form: the address of the page at the root that shows it, the
     * address new messages are emailed to and a sentence under the form. Each
     * is empty when nobody has set it, and with no page there is no form.
     *
     * @return array{page: string, email: string, note: string}
     */
    public function contact(): array
    {
        $saved = $this->saved()['contact'] ?? null;
        $text = fn (string $key): string => is_array($saved) && is_string($saved[$key] ?? null) ? $saved[$key] : '';

        return ['page' => $text('page'), 'email' => $text('email'), 'note' => $text('note')];
    }

    /**
     * Whether an entry under this address is the page the contact form is on.
     */
    public function isContactPage(FrontendRoute $route, mixed $slug): bool
    {
        $page = $this->contact()['page'];

        return $page !== '' && $route->isRoot() && $slug === $page;
    }

    /**
     * Gives the contact form's page its new address, unless another page has
     * been chosen meanwhile.
     */
    public function moveContactPage(string $from, string $to): void
    {
        $this->site->changeSettings(function (array $settings) use ($from, $to) {
            if (($settings['frontend']['contact']['page'] ?? null) === $from) {
                $settings['frontend']['contact']['page'] = $to;
            }

            return $settings;
        });
    }

    /**
     * The address of the home page as stored, or empty when none is chosen. It
     * asks the database nothing, so an ordinary save of an entry stays cheap.
     */
    public function homeAddress(): string
    {
        foreach (array_map(FrontendRoute::fromArray(...), $this->stored()) as $row) {
            if ($row->isRoot()) {
                return $row->homeSlug ?? '';
            }
        }

        return '';
    }

    /**
     * Gives the home page its new address, unless another has been named
     * meanwhile.
     */
    public function moveHomePage(string $from, string $to): void
    {
        $this->site->changeSettings(function (array $settings) use ($from, $to) {
            foreach ($settings['frontend']['routes'] ?? [] as $position => $row) {
                $route = FrontendRoute::fromArray(is_array($row) ? $row : []);

                if ($route->isRoot() && $route->homeSlug === $from) {
                    $settings['frontend']['routes'][$position]['home_slug'] = $to;
                }
            }

            return $settings;
        });
    }

    public function business(): Business
    {
        return Business::fromStored($this->saved()['business'] ?? null);
    }

    /**
     * The file id of the logo, or null. The file itself can be gone.
     */
    public function logo(): ?string
    {
        $logo = $this->saved()['logo'] ?? null;

        return is_string($logo) && $logo !== '' ? $logo : null;
    }

    public function color(): ?BrandColor
    {
        return BrandColor::from($this->saved()['color'] ?? null);
    }

    /**
     * Every stored row whose model still exists, working or not, in the order
     * they were saved. What the admin edits, where routes() is what visitors
     * get.
     *
     * @return list<FrontendRoute>
     */
    public function rows(): array
    {
        $rows = array_map(FrontendRoute::fromArray(...), $this->stored());

        if ($rows === []) {
            return [];
        }

        $ids = array_values(array_unique(array_map(fn (FrontendRoute $row) => $row->modelId, $rows)));
        $models = SchemaModel::query()->whereIn('id', $ids)->pluck('id')->flip();
        $existing = array_values(array_filter($rows, fn (FrontendRoute $row) => $models->has($row->modelId)));

        return $this->withFittingFields($existing, $this->fieldsByModel($ids));
    }

    /**
     * The rows without a description, picture, menu or order field that no
     * longer fits. A page does without any of them, so they never take an
     * address down.
     *
     * @param  list<FrontendRoute>  $rows
     * @param  array<int, array<string, SchemaField>>  $fields
     * @return list<FrontendRoute>
     */
    private function withFittingFields(array $rows, array $fields): array
    {
        return array_map(function (FrontendRoute $row) use ($fields) {
            $own = $fields[$row->modelId] ?? [];

            $box = $own[$row->menuField ?? ''] ?? null;
            $order = $own[$row->orderField ?? ''] ?? null;
            $ordered = $this->fits($order, self::ORDER_TYPES) && $order->filterable;

            return $row->withOptionalFields(
                $this->fits($own[$row->descriptionField ?? ''] ?? null, self::DESCRIPTION_TYPES) ? $row->descriptionField : null,
                $this->fits($own[$row->imageField ?? ''] ?? null, ['file']) ? $row->imageField : null,
                $this->fits($box, ['checkbox']) && $box->filterable ? $row->menuField : null,
                $ordered ? $row->orderField : null,
                $ordered && $row->orderDown,
                $ordered && $order->type === 'datetime' && $row->hidePast,
            );
        }, $rows);
    }

    /**
     * @param  list<string>  $types
     */
    private function fits(?SchemaField $field, array $types): bool
    {
        return $field !== null && in_array($field->type, $types, true);
    }

    /**
     * What is wrong with the rows, in sentences for the admin, under the
     * position of the row each belongs to. Empty when the table is valid.
     *
     * @param  array<array-key, mixed>  $rows  The rows as submitted.
     * @return array<int, list<string>>
     */
    public function problems(array $rows): array
    {
        $routes = array_map(fn ($row) => FrontendRoute::fromArray(is_array($row) ? $row : []), array_values($rows));
        $ids = array_values(array_unique(array_filter(array_map(fn (FrontendRoute $route) => $route->modelId, $routes))));
        $models = SchemaModel::query()->whereIn('id', $ids)->get()->keyBy('id');
        $fields = $this->fieldsByModel($ids);
        $described = [];

        $public = array_column(array_map(fn (PublicModel $row) => $row->toArray(), $this->public->models()), 'published_field', 'model_id');
        // A model made private keeps its row, so the rest of the page can
        // still be saved.
        $kept = array_flip(array_map(fn (FrontendRoute $row) => $row->modelId, $this->rows()));

        $problems = [];
        $taken = [];
        $published = [];

        foreach ($routes as $position => $route) {
            $model = $models[$route->modelId] ?? null;

            if ($route->modelId === 0) {
                $problems[$position][] = 'Pick a model for each address.';

                continue;
            }

            if ($model === null || $model->isDeleting()) {
                $problems[$position][] = "This model doesn't exist or is being deleted.";

                continue;
            }

            if (isset($published[$model->id])) {
                $problems[$position][] = 'This model is already published at another address.';
            }

            $published[$model->id] = true;

            if (! array_key_exists($model->id, $public) && ! isset($kept[$model->id])) {
                $problems[$position][] = "This model isn't public yet. Make it public under Public access first. That also opens every field of its published entries to outside apps.";
            }

            $description = $described[$model->id] ??= $this->stardust->describeModel($model->stardust_model_id);

            foreach ([
                ...$this->pathProblems($route, $taken, $position),
                ...$this->slugFieldProblems($route, $fields[$model->id] ?? [], $description),
                ...$this->titleFieldProblems($route, $fields[$model->id] ?? []),
                ...$this->optionalFieldProblems($route, $fields[$model->id] ?? []),
                ...$this->menuFieldProblems($route, $fields[$model->id] ?? [], $description, $public[$model->id] ?? null),
                ...$this->orderProblems($route, $fields[$model->id] ?? [], $description),
                ...$this->pageProblems($route),
            ] as $message) {
                $problems[$position][] = $message;
            }
        }

        return $problems;
    }

    /**
     * Saves the table. A row that was stored for a model since made private is
     * kept, and shows nothing until the model is public again.
     *
     * @param  array<array-key, mixed>  $rows
     * @param  array{description?: string, assistants?: bool, search?: bool, business?: array<string, mixed>, contact?: array{page: string, email: string, note: string}, logo?: string|null, color?: string|null, menu?: list<string>}  $choices  The rest of the page. What is left out stays as it is.
     *
     * @throws InvalidFrontendSettings
     */
    public function save(array $rows, array $choices = []): void
    {
        $problems = $this->problems($rows);

        if ($problems !== []) {
            throw new InvalidFrontendSettings($problems);
        }

        $routes = array_map(fn ($row) => FrontendRoute::fromArray(is_array($row) ? $row : []), array_values($rows));
        $labels = SchemaModel::query()->whereIn('id', array_map(fn (FrontendRoute $route) => $route->modelId, $routes))->pluck('label', 'id');

        $stored = array_map(function (FrontendRoute $route) use ($labels) {
            $row = $route->toArray();
            $row['label'] = $route->label === '' ? (string) $labels[$route->modelId] : $route->label;

            return $row;
        }, $routes);

        $this->site->changeSettings(function (array $settings) use ($stored, $choices) {
            $frontend = is_array($settings['frontend'] ?? null) ? $settings['frontend'] : [];

            return [...$settings, 'frontend' => [...$frontend, ...$choices, 'routes' => $stored]];
        });
    }

    /**
     * Everything the module keeps in the site's settings.
     *
     * @return array<array-key, mixed>
     */
    private function saved(): array
    {
        $saved = $this->site->get()->settings['frontend'] ?? [];

        return is_array($saved) ? $saved : [];
    }

    /**
     * The saved rows, as arrays.
     *
     * @return list<array<array-key, mixed>>
     */
    private function stored(): array
    {
        $rows = $this->saved()['routes'] ?? [];

        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    /**
     * Every field of these models, by model id and then field uuid.
     *
     * @param  list<int>  $modelIds
     * @return array<int, array<string, SchemaField>>
     */
    private function fieldsByModel(array $modelIds): array
    {
        $fields = [];

        foreach ($modelIds === [] ? [] : SchemaField::query()->whereIn('model_id', $modelIds)->get() as $field) {
            $fields[$field->model_id][$field->id] = $field;
        }

        return $fields;
    }

    /**
     * @param  array<string, int>  $taken  Addresses used by earlier rows, by address and then row position. Updated.
     * @return list<string>
     */
    private function pathProblems(FrontendRoute $route, array &$taken, int $position): array
    {
        $path = $route->path;
        $problems = [];

        if ($path !== '' && (strlen($path) > self::MOST_PATH || ! preg_match(self::ADDRESS_PATTERN, $path))) {
            $problems[] = 'An address is made of lowercase letters, digits and single hyphens, up to '.self::MOST_PATH.' characters.';
        } elseif ($this->conflicts->uses($path)) {
            $problems[] = 'This address is used by StarSystem. Pick another.';
        }

        if (isset($taken[$path])) {
            $problems[] = $path === '' ? 'Only one model can have no address.' : 'Another row already uses this address.';
        }

        $taken[$path] ??= $position;

        return $problems;
    }

    /**
     * @param  array<string, SchemaField>  $fields
     * @return list<string>
     */
    private function slugFieldProblems(FrontendRoute $route, array $fields, ?ModelDescription $description): array
    {
        $field = $fields[$route->slugField] ?? null;

        if ($field === null) {
            return ["Pick the field that holds each entry's address."];
        }

        if ($field->type !== 'text') {
            return ["\"{$field->label}\" can't hold an address. Pick a text field."];
        }

        if (! $field->filterable) {
            return ["Make \"{$field->label}\" filterable in the builder so entries can be found by it."];
        }

        if (! $field->required) {
            return ["Make \"{$field->label}\" required so every entry has an address."];
        }

        return $this->indexed($field, $description) ? [] : [$this->stillIndexing($field)];
    }

    /**
     * @param  array<string, SchemaField>  $fields
     * @return list<string>
     */
    private function titleFieldProblems(FrontendRoute $route, array $fields): array
    {
        $field = $fields[$route->titleField] ?? null;

        if ($field === null) {
            return ['Pick the field that names each entry.'];
        }

        return in_array($field->type, self::TITLE_TYPES, true)
            ? []
            : ["\"{$field->label}\" can't name entries. Pick a text, text area, email or URL field."];
    }

    /**
     * @param  array<string, SchemaField>  $fields
     * @return list<string>
     */
    private function optionalFieldProblems(FrontendRoute $route, array $fields): array
    {
        return [
            ...($route->descriptionField === null || $this->fits($fields[$route->descriptionField] ?? null, self::DESCRIPTION_TYPES)
                ? [] : ['Pick a text, text area or rich text field for the description, or leave it on automatic.']),
            ...($route->imageField === null || $this->fits($fields[$route->imageField] ?? null, ['file'])
                ? [] : ['Pick a file field for the picture, or leave it on automatic.']),
        ];
    }

    /**
     * @param  array<string, SchemaField>  $fields
     * @return list<string>
     */
    private function menuFieldProblems(FrontendRoute $route, array $fields, ?ModelDescription $description, ?string $publishedField): array
    {
        if ($route->menuField === null) {
            return [];
        }

        if (! $route->isRoot()) {
            return ['Only pages of the model with no address can be put in the menu.'];
        }

        $field = $fields[$route->menuField] ?? null;

        if ($field === null) {
            return ['Pick a tick box for the menu, or choose none.'];
        }

        if ($field->type !== 'checkbox') {
            return ["\"{$field->label}\" can't be used for the menu. Pick a tick box."];
        }

        if (! $field->filterable) {
            return ["Make \"{$field->label}\" filterable in the builder so the menu can be read by it."];
        }

        if ($route->menuField === $publishedField) {
            return ['Pick another box than the one that publishes the entry.'];
        }

        return $this->indexed($field, $description) ? [] : [$this->stillIndexing($field)];
    }

    /**
     * @param  array<string, SchemaField>  $fields
     * @return list<string>
     */
    private function orderProblems(FrontendRoute $route, array $fields, ?ModelDescription $description): array
    {
        $field = $fields[$route->orderField ?? ''] ?? null;
        $problem = match (true) {
            $route->orderField === null => null,
            $field === null => 'Pick a field for the order of the list, or leave it on newest first.',
            ! $this->fits($field, self::ORDER_TYPES) => "\"{$field->label}\" can't put a list in order. Pick a date, number or text field.",
            ! $field->filterable => "Make \"{$field->label}\" filterable in the builder so the list can be put in order by it.",
            ! $this->indexed($field, $description) => $this->stillIndexing($field),
            default => null,
        };

        return array_values(array_filter([
            $problem,
            $route->hidePast && $field?->type !== 'datetime' ? 'Choose a date to leave out what is over.' : null,
        ]));
    }

    /**
     * @return list<string>
     */
    private function pageProblems(FrontendRoute $route): array
    {
        $problems = [];

        if ($route->list && $route->path === '') {
            $problems[] = 'A list needs an address.';
        }

        if ($route->homeSlug !== null && $route->path !== '') {
            $problems[] = 'Only the model with no address has a home page.';
        } elseif ($route->homeSlug !== null && (strlen($route->homeSlug) > 120 || ! preg_match(self::ADDRESS_PATTERN, $route->homeSlug))) {
            $problems[] = 'The home page address is made of lowercase letters, digits and single hyphens.';
        }

        if (mb_strlen($route->label) > self::MOST_LABEL) {
            $problems[] = 'The menu label can be up to '.self::MOST_LABEL.' characters.';
        }

        return $problems;
    }

    private function indexed(SchemaField $field, ?ModelDescription $description): bool
    {
        return $description?->field($field->key)->isIndexed ?? false;
    }

    private function stillIndexing(SchemaField $field): string
    {
        return "\"{$field->label}\" is still being indexed. Try again in a minute, once the background work has run.";
    }
}
