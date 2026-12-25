<?php

namespace Modules\Frontend;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Mail\MailSetup;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\Modules\ModulePageProps;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicEntries;
use App\PublicAccess\PublicModel;
use App\Sites\CurrentSite;
use App\StarDust\StarDustService;
use Illuminate\Http\Request;
use Modules\Frontend\Blocks\ThemeBlocks;
use Modules\Frontend\Contact\ContactForm;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotIndexedException;

/**
 * What the Website page shows: the themes, the address table with what each
 * row can be made of, and the menu as visitors get it.
 */
final class SitePageProps implements ModulePageProps
{
    /** The most root pages a list offers to choose from. Beyond it the address is typed. */
    private const MOST_PAGES = 100;

    public function __construct(
        private readonly ThemeManager $themes,
        private readonly FrontendSettings $settings,
        private readonly PublicAccess $public,
        private readonly CurrentSite $site,
        private readonly StarDustService $stardust,
        private readonly SiteLogo $logo,
        private readonly OldAddresses $oldAddresses,
        private readonly ContactForm $form,
        private readonly ThemeBlocks $themeBlocks,
        private readonly EntryManager $entries,
        private readonly PublicEntries $publicEntries,
        private readonly SiteAccess $access,
        private readonly Menu $menu,
    ) {}

    public function props(Request $request): array
    {
        $site = $this->site->get();
        $inUse = $this->themes->find($site->theme ?? '') ?? $this->themes->find(config()->string('starsystem.themes.default'));

        return [
            'themes' => collect($this->themes->installed())->map(fn ($theme, $folder) => [
                'name' => $folder,
                'title' => $theme->manifest->name,
                'version' => $theme->manifest->version,
                'description' => $theme->manifest->description,
                'author' => $theme->manifest->author,
                'shows_contact_form' => $theme->prints('contact') || $this->form->isInBlocks(),
                'block_problems' => $theme->name === $inUse?->name ? $this->blockProblems($theme) : [],
            ])->values()->all(),
            'broken' => collect($this->themes->problems())->map(fn ($message, $folder) => ['folder' => $folder, 'message' => $message])->values()->all(),
            'theme' => $site->theme !== null && $this->themes->find($site->theme) !== null ? $site->theme : null,
            'defaultTheme' => config()->string('starsystem.themes.default'),
            'description' => $this->settings->description(),
            'assistants' => $this->settings->offersMarkdown(),
            'search' => $this->settings->inSearch(),
            'mostDescription' => FrontendSettings::MOST_DESCRIPTION,
            'business' => $this->business(),
            'contact' => $this->settings->contact(),
            // Only meant for a chosen page, so true when there is none.
            'contact_shown' => $this->settings->contact()['page'] === '' || $this->form->isShown(),
            'mail' => MailSetup::configured(),
            'may_choose_recipient' => $request->user()?->can('frontend.messages') ?? false,
            'logo' => $this->settings->logo(),
            // The address of the chosen picture, to show what is chosen.
            'logo_url' => $this->logo->file($site->name)?->url,
            'color' => $this->settings->color()?->hex,
            // Rows of models that are private for now too, or saving the page
            // would drop them.
            'routes' => array_map(fn (FrontendRoute $route) => $route->toArray(), $this->settings->rows()),
            'pages' => $this->pages($request->user()),
            'menu' => $this->menu(),
            'oldAddresses' => $this->oldAddresses->list(),
            'models' => $this->models(),
            'editable' => $request->user()?->can('frontend.update') ?? false,
            'save_url' => route('frontend.site.update', absolute: false),
            'guide_url' => route('admin.guides.show', 'themes', absolute: false),
            'public_access_url' => $request->user()?->can(Ability::PUBLIC_ACCESS_VIEW)
                ? route('admin.public-access.index', absolute: false)
                : null,
        ];
    }

    /**
     * The lines of the menu after Home, in the order visitors get them.
     *
     * @return list<array{key: string, label: string}>
     */
    private function menu(): array
    {
        $match = FrontendMatch::none()->withRoutes($this->settings->routes());

        return array_map(fn (array $line) => ['key' => $line['key'], 'label' => $line['label']], $this->menu->lines($match));
    }

    /**
     * The pages at the root address, to choose the home page and the page with
     * the contact form from. Null when there is no saved root row, or its
     * model or fields are gone, or the account may see none of the pages.
     * Someone who may not see the model's entries gets the public ones only.
     *
     * @return array{model_id: int, complete: bool, drafts: bool, rows: list<array{address: string, title: string, published: bool}>}|null
     */
    private function pages(?User $user): ?array
    {
        $root = collect($this->settings->rows())->first(fn (FrontendRoute $row) => $row->isRoot());
        $model = $root === null ? null : SchemaModel::query()->where('status', SchemaModel::ACTIVE)->find($root->modelId);
        $address = $model?->fields->firstWhere('id', $root->slugField);
        $title = $model?->fields->firstWhere('id', $root->titleField);

        if ($user === null || $model === null || $address === null || $title === null) {
            return null;
        }

        $public = $this->public->forModel($model);
        $box = $public?->publishedField === null ? null : $model->fields->firstWhere('id', $public->publishedField);
        $select = array_values(array_unique([$address->key, $title->key, ...($box === null ? [] : [$box->key])]));

        $drafts = $this->access->allows($user, Ability::ENTRIES_VIEW, $model->id);

        if ($drafts) {
            $page = $this->entries->page($model, pageSize: self::MOST_PAGES + 1, select: $select);
        } elseif ($public === null) {
            return null;
        } else {
            try {
                $page = $this->publicEntries->page($model, $public, null, self::MOST_PAGES + 1, select: $select);
            } catch (FieldNotIndexedException|FieldNotFilterableException) {
                return null;
            }
        }

        $rows = [];

        foreach (array_slice($page->rows, 0, self::MOST_PAGES) as $entry) {
            $slug = $entry->fields[$address->key] ?? null;

            // Only an address a visitor can open, and each one once.
            if (! is_string($slug) || preg_match(FrontendSettings::ADDRESS_PATTERN, $slug) !== 1) {
                continue;
            }

            $name = $entry->fields[$title->key] ?? null;
            $published = $public !== null && $this->publicEntries->isVisible($entry, $model, $public);

            if (! isset($rows[$slug]) || $published) {
                $rows[$slug] = ['address' => $slug, 'title' => is_scalar($name) ? PlainText::oneLine((string) $name) : '', 'published' => $published];
            }
        }

        $rows = array_values($rows);
        usort($rows, fn (array $a, array $b) => strnatcasecmp($a['title'], $b['title']) ?: strcmp($a['address'], $b['address']));

        return [
            'model_id' => $model->id,
            'complete' => $page->nextCursor === null && count($page->rows) <= self::MOST_PAGES,
            'drafts' => $drafts,
            'rows' => $rows,
        ];
    }

    /**
     * A sentence for each block of the theme that is left out.
     *
     * @return list<string>
     */
    private function blockProblems(Theme $theme): array
    {
        $lines = [];

        foreach ($this->themeBlocks->problems($theme) as $name => $reason) {
            $which = $name === '' ? 'The blocks of this theme are' : "The block {$name} of this theme is";
            $lines[] = "{$which} left out. {$reason}";
        }

        return $lines;
    }

    /**
     * The links are edited as text, one a line.
     *
     * @return array<string, string>
     */
    private function business(): array
    {
        $business = $this->settings->business();

        return [...$business->toArray(), 'links' => implode("\n", $business->links)];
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
        $public = array_column(array_map(fn (PublicModel $model) => $model->toArray(), $this->public->models()), 'published_field', 'model_id');

        return $models->map(function (SchemaModel $model) use ($fields, $public) {
            $described = $this->stardust->describeModel($model->stardust_model_id);

            return [
                'id' => $model->id,
                'label' => $model->label,
                'slug' => $model->slug,
                'public' => array_key_exists($model->id, $public),
                'published_field' => $public[$model->id] ?? null,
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
