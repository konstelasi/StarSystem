<?php

namespace Modules\Frontend;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Sites\CurrentSite;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotIndexedException;

/**
 * /llms.txt, a table of contents for AI assistants. It names the site and
 * links the first entries of each address as Markdown, in its list's order.
 */
final class LlmsText
{
    /** How many entries of one address are listed. */
    public const MOST = 100;

    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly FrontendRouter $router,
        private readonly PublicAccess $access,
        private readonly ListOrder $order,
        private readonly EntryPresenter $presenter,
        private readonly MainAddress $address,
        private readonly CurrentSite $site,
    ) {}

    public function write(): string
    {
        $routes = $this->settings->routes();
        $models = SchemaModel::query()->whereIn('id', array_map(fn (FrontendRoute $route) => $route->modelId, $routes))->get()->keyBy('id');
        $public = collect($this->access->models())->keyBy(fn (PublicModel $model) => $model->modelId);
        $description = Markdown::text($this->settings->description());

        $parts = ['# '.Markdown::text($this->site->get()->name), $description === '' ? '' : '> '.$description, $this->contact()];

        foreach ($routes as $route) {
            $model = $models->get($route->modelId);
            $rule = $public->get($route->modelId);
            $lines = $model === null || $rule === null ? [] : $this->entries($routes, $route, $model, $rule);

            // An address with nothing to read is not mentioned.
            if ($lines !== []) {
                array_push($parts, '## '.Markdown::text($route->label), implode("\n", $lines));
            }
        }

        return implode("\n\n", array_filter($parts, fn (string $part) => $part !== ''))."\n";
    }

    /**
     * The business details as a list, or "" when the owner gave none.
     */
    private function contact(): string
    {
        $business = $this->settings->business();
        $locale = $this->site->get()->locale ?: config()->string('app.locale');
        $lines = [];

        foreach ([
            'Address' => str_replace("\n", ', ', $business->address),
            'Phone' => $business->phone,
            'Email' => $business->email,
            'Opening hours' => str_replace("\n", ', ', $business->hours),
        ] as $label => $value) {
            if ($value !== '') {
                $lines[] = '- '.__($label, [], $locale).': '.Markdown::inline($value);
            }
        }

        foreach ($business->forTheme()['links'] as $link) {
            $lines[] = '- '.Markdown::link(Markdown::inline($link['label']), $link['url']);
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<FrontendRoute>  $routes
     * @return list<string>
     */
    private function entries(array $routes, FrontendRoute $route, SchemaModel $model, PublicModel $public): array
    {
        $fields = array_values($model->fields
            ->whereIn('id', array_filter([$route->slugField, $route->titleField, $route->descriptionField]))
            ->map(fn (SchemaField $field) => $field->key)
            ->all());
        $slug = $model->fields->firstWhere('id', $route->slugField)->key ?? '';

        try {
            $page = $this->order->page($route, $model, $public, null, self::MOST, $fields);
        } catch (FieldNotIndexedException|FieldNotFilterableException $e) {
            report($e);

            return [];
        }

        $lines = [];

        foreach ($page->rows as $row) {
            if (! $this->router->hasPage($routes, $route, (string) ($row->fields[$slug] ?? ''))) {
                continue;
            }

            $entry = $this->presenter->outline($row, $model, $route);
            $about = Markdown::inline($entry->ownDescription());
            $lines[] = '- '.$this->link($entry->title, $entry->url).($about === '' ? '' : ': '.$about);
        }

        if ($lines !== [] && $page->nextCursor !== null && $route->list) {
            $rest = $route->orderField === null ? 'the full list, with older entries' : 'the full list, with more entries';
            $lines[] = '- '.$this->link($route->label, $this->address->to($route->path)).': '.__($rest, [], $this->site->get()->locale ?: config()->string('app.locale'));
        }

        return $lines;
    }

    private function link(string $title, string $page): string
    {
        return Markdown::link(Markdown::inline(PlainText::oneLine($title)), $this->address->markdown($page));
    }
}
