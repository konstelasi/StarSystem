<?php

namespace Modules\Frontend;

use App\Blocks\BlockList;
use App\Blocks\BlockType;
use App\Blocks\BlockTypeRegistry;
use App\Blocks\FieldFiles;
use App\Entries\EntryManager;
use App\Entries\HtmlCleaner;
use App\Files\File;
use App\Files\PictureSizes;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicEntries;
use App\PublicAccess\PublicModel;
use App\Schema\FieldTypes\Core\RelationType;
use App\Schema\FieldTypes\FieldTypeRegistry;
use App\Schema\OptionsSource;
use App\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Modules\Frontend\Blocks\ContactBlock;
use Modules\Frontend\Blocks\NewestBlock;
use StarDust\Read\Entry;

/**
 * Turns an entry into what a theme receives. It does the reading a theme
 * must not do for itself: the files an entry names and the entries it
 * links to are looked up here, once, with the current site's scope, and a
 * linked entry that a visitor may not see is left out.
 *
 * Use one presenter for a whole page. It remembers the address table and
 * the models it has read, so a list of entries doesn't read them again for
 * each one.
 */
class EntryPresenter
{
    /** @var array<int, FrontendRoute>|null By model id. */
    private ?array $routes = null;

    /** @var array<int, PublicModel>|null By model id. */
    private ?array $publicModels = null;

    /** @var array<int, SchemaModel|null> By model id. */
    private array $models = [];

    public function __construct(
        private readonly HtmlCleaner $cleaner,
        private readonly EntryManager $entries,
        private readonly FrontendSettings $settings,
        private readonly PublicAccess $access,
        private readonly PublicEntries $public,
        private readonly CurrentSite $site,
        private readonly FieldTypeRegistry $types,
        private readonly PictureSizes $sizes,
        private readonly BlockTypeRegistry $blockTypes,
    ) {}

    /**
     * @param  bool  $withLists  False leaves out its "Entries from a list" blocks and the contact form, for an entry that is itself shown in such a block.
     */
    public function present(Entry $entry, SchemaModel $model, FrontendRoute $route, bool $withLists = true): PresentedEntry
    {
        return $this->make($entry, $model, $route, $this->files($entry, $model), $this->links($entry, $model), true, $withLists);
    }

    /**
     * The entry without its files, links and blocks, which take work of their
     * own. Enough for its title, address and chosen description, so a long list of
     * them stays quick.
     */
    public function outline(Entry $entry, SchemaModel $model, FrontendRoute $route): PresentedEntry
    {
        return $this->make($entry, $model, $route, [], [], false);
    }

    /**
     * @param  array<string, PresentedFile>  $files
     * @param  array<string, list<PresentedLink>>  $links
     */
    private function make(Entry $entry, SchemaModel $model, FrontendRoute $route, array $files, array $links, bool $withBlocks, bool $withLists = true): PresentedEntry
    {
        $fields = [];

        foreach ($model->fields as $field) {
            $value = $this->value($entry, $field);
            $fields[$field->key] = [
                'label' => $field->label,
                'type' => $field->type,
                'value' => $value,
                'labels' => $this->optionLabels($field),
                'date_only' => (bool) ($field->settings['date_only'] ?? false),
                'text' => $this->types->moduleText($field->type, $value, $field->settings),
            ];
        }

        $slugKey = $this->key($model, $route->slugField);
        $titleKey = $this->key($model, $route->titleField);
        $slug = $slugKey === null ? '' : $this->scalar($entry->fields[$slugKey] ?? null);
        $title = $titleKey === null ? '' : $this->scalar($entry->fields[$titleKey] ?? null);

        // Only published entries are public, so a page that printed the box would always say yes.
        $publishedField = $this->publicModels()[$model->id]->publishedField ?? null;
        $publishedKey = $publishedField === null ? null : $this->key($model, $publishedField);

        $url = $this->address($route, $slug);

        return new PresentedEntry(
            id: $entry->id,
            url: $url,
            title: $title !== '' ? $title : ($slug !== '' ? $slug : 'Untitled'),
            createdAt: CarbonImmutable::instance($entry->createdAt),
            fields: $fields,
            cleaner: $this->cleaner,
            leave: array_values(array_filter([$slugKey, $titleKey, $publishedKey, $route->menuField === null ? null : $this->key($model, $route->menuField)])),
            files: $files,
            links: $links,
            locale: $this->site->get()->locale ?: config()->string('app.locale'),
            timezone: $this->site->get()->timezone,
            changedAt: $this->entries->savedAt($entry),
            describedBy: $route->descriptionField === null ? null : $this->key($model, $route->descriptionField),
            picturedBy: $route->imageField === null ? null : $this->key($model, $route->imageField),
            orderedBy: $route->orderField === null ? null : $this->key($model, $route->orderField),
            // An entry shown in the list of another page brings neither a list nor the form.
            blocks: $withBlocks ? $this->blocks($entry, $model, $url, $files, $withLists, $withLists && $this->settings->isContactPage($route, $slug)) : [],
        );
    }

    /**
     * The blocks of each blocks field that a page can show. One whose type
     * nothing defines is left out, since nobody knows which of its values are
     * meant to be seen. So is a Contact form block, except the first one on
     * the form's page.
     *
     * @param  array<string, PresentedFile>  $files
     * @return array<string, list<PresentedBlock>>
     */
    private function blocks(Entry $entry, SchemaModel $model, string $url, array $files, bool $withLists, bool $takesForm): array
    {
        $blocks = [];

        foreach ($model->fields as $field) {
            if ($field->type !== 'blocks') {
                continue;
            }

            foreach (BlockList::read($this->value($entry, $field)) as $block) {
                $type = $this->blockTypes->find($block['type']);

                if ($type === null || (! $withLists && $block['type'] === NewestBlock::KEY)) {
                    continue;
                }

                if ($block['type'] === ContactBlock::KEY) {
                    if (! $takesForm) {
                        continue;
                    }

                    $takesForm = false;
                }

                $blocks[$field->key][] = $this->block($block, $type, $entry, $url, $files);
            }
        }

        return $blocks;
    }

    /**
     * @param  array{id: string, type: string, data: array<string, mixed>}  $block
     * @param  array<string, PresentedFile>  $files
     */
    private function block(array $block, BlockType $type, Entry $entry, string $url, array $files): PresentedBlock
    {
        $values = [];
        $wordKeys = [];

        foreach ($type->fields() as $value) {
            $values[$value->key] = [
                'label' => $value->label,
                'type' => $value->type,
                'value' => $block['data'][$value->key] ?? null,
                'labels' => $this->optionLabels($value->field()),
            ];

            if ($value->linkText !== null) {
                $wordKeys[$value->key] = $value->linkText;
            }
        }

        return new PresentedBlock($block['id'], $block['type'], $type->label(), new PresentedEntry(
            id: $entry->id,
            url: $url,
            title: '',
            createdAt: CarbonImmutable::instance($entry->createdAt),
            fields: $values,
            cleaner: $this->cleaner,
            files: $files,
            locale: $this->site->get()->locale ?: config()->string('app.locale'),
            timezone: $this->site->get()->timezone,
        ), $wordKeys);
    }

    /**
     * What the entry holds in a field, without its hidden blocks. Everything
     * a theme receives is read through this, since a theme can ask for the
     * value itself.
     */
    private function value(Entry $entry, SchemaField $field): mixed
    {
        $value = $entry->fields[$field->key] ?? null;

        return $field->type === 'blocks' ? BlockList::visible($value) : $value;
    }

    /**
     * The address of an entry. The home page entry is the site's root.
     */
    public function address(FrontendRoute $route, string $slug): string
    {
        if ($route->isRoot() && $route->homeSlug !== null && $slug === $route->homeSlug) {
            return url('/');
        }

        return url($route->isRoot() ? $slug : $route->path.'/'.$slug);
    }

    /**
     * The files the entry names, in its file fields and its blocks, by
     * lowercase uuid, in one query. File sees the current site only, so a uuid from another site
     * or a file in the trash is simply not there.
     *
     * @return array<string, PresentedFile>
     */
    private function files(Entry $entry, SchemaModel $model): array
    {
        $uuids = [];

        foreach ($model->fields as $field) {
            array_push($uuids, ...FieldFiles::ids($field, $this->value($entry, $field)));
        }

        if ($uuids === []) {
            return [];
        }

        $files = [];

        foreach (File::query()->whereIn('uuid', array_unique($uuids))->get() as $file) {
            $files[strtolower($file->uuid)] = $this->presentFile($file);
        }

        return $files;
    }

    /**
     * A file of the current site as a theme sees it.
     *
     * @param  string|null  $alt  In place of the file's own alternative text.
     */
    public function presentFile(File $file, ?string $alt = null): PresentedFile
    {
        return new PresentedFile(
            $file->url(),
            $file->original_name,
            $file->mime,
            $alt ?? (string) $file->alt,
            $this->sizes->srcset($file),
            $file->width,
            $file->height,
        );
    }

    /**
     * The linked entries a visitor may see, by relation field key. An entry
     * of a private model is left out, and so is one that is in the trash or
     * not published. A public model with no address still shows its entries,
     * as names without a link.
     *
     * @return array<string, list<PresentedLink>>
     */
    private function links(Entry $entry, SchemaModel $model): array
    {
        $links = [];

        foreach ($model->fields as $field) {
            if ($field->type !== 'relation') {
                continue;
            }

            $ids = RelationType::ids($entry->fields[$field->key] ?? null);
            $link = RelationType::target($field->settings);
            $target = $link['model'] === null ? null : $this->model($link['model']);

            $public = $target === null ? null : $this->publicModels()[$target->id] ?? null;

            if ($ids === [] || $target === null || $public === null) {
                continue;
            }

            $route = $this->routes()[$target->id] ?? null;
            $found = $this->entries->getMany($target, $ids);

            foreach ($ids as $id) {
                $linked = $found[$id] ?? null;

                if ($linked === null || ! $this->public->isVisible($linked, $target, $public)) {
                    continue;
                }

                $slugKey = $route === null ? null : $this->key($target, $route->slugField);
                $slug = $slugKey === null ? '' : $this->scalar($linked->fields[$slugKey] ?? null);

                $links[$field->key][] = new PresentedLink(
                    $linked->id,
                    $this->name($linked, $target, $link['label_field'], $route, $slug),
                    $route === null || $slug === '' ? null : $this->address($route, $slug),
                );
            }
        }

        return $links;
    }

    /**
     * What names a linked entry: the field the relation was set up to name
     * entries by, else the title field of the model's address, else its address.
     */
    private function name(Entry $linked, SchemaModel $target, ?string $labelField, ?FrontendRoute $route, string $slug): string
    {
        foreach ([$labelField, $route?->titleField] as $uuid) {
            $key = $uuid === null ? null : $this->key($target, $uuid);
            $text = $key === null ? '' : $this->scalar($linked->fields[$key] ?? null);

            if ($text !== '') {
                return $text;
            }
        }

        return $slug !== '' ? $slug : 'Untitled';
    }

    /**
     * The labels of a choice field's static options by stored value.
     *
     * @return array<string, string>
     */
    private function optionLabels(SchemaField $field): array
    {
        $source = $field->settings['options'] ?? null;

        if (! in_array($field->type, ['select', 'radio', 'checkboxes'], true) || ($source['kind'] ?? null) !== 'static' || OptionsSource::staticValues($source) === null) {
            return [];
        }

        $labels = [];

        foreach ($source['options'] as $option) {
            $labels[(string) $option['value']] = (string) $option['label'];
        }

        return $labels;
    }

    /**
     * @return array<int, FrontendRoute>
     */
    private function routes(): array
    {
        if ($this->routes === null) {
            $this->routes = [];

            foreach ($this->settings->routes() as $route) {
                $this->routes[$route->modelId] ??= $route;
            }
        }

        return $this->routes;
    }

    /**
     * @return array<int, PublicModel>
     */
    private function publicModels(): array
    {
        if ($this->publicModels === null) {
            $this->publicModels = [];

            foreach ($this->access->models() as $public) {
                $this->publicModels[$public->modelId] = $public;
            }
        }

        return $this->publicModels;
    }

    private function model(int $id): ?SchemaModel
    {
        if (! array_key_exists($id, $this->models)) {
            $model = SchemaModel::query()->find($id);
            $this->models[$id] = $model !== null && ! $model->isDeleting() ? $model : null;
        }

        return $this->models[$id];
    }

    private function key(SchemaModel $model, string $uuid): ?string
    {
        /** @var SchemaField|null $field */
        $field = $model->fields->firstWhere('id', $uuid);

        return $field?->key;
    }

    private function scalar(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
