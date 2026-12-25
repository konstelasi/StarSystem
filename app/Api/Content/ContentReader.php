<?php

namespace App\Api\Content;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\Api\ApiCaller;
use App\Api\Refusal;
use App\Entries\EntryManager;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;

/**
 * Reads the site's models and entries for one caller, in the forms the content
 * API promises. The HTTP addresses, the tools for AI apps and a module that
 * shows content all ask here, so what a caller sees is decided once.
 *
 * Every question can end in a Refusal, which holds the code and the sentence
 * an app gets.
 */
final class ContentReader
{
    public function __construct(
        private readonly EntryManager $entries,
        private readonly EntryForms $forms,
        private readonly ModelForms $models,
        private readonly ListQuery $lists,
        private readonly PublicAccess $public,
    ) {}

    /**
     * Whoever asks without a key. It sees the published entries of the public
     * models of the current site.
     */
    public function withoutKey(): ApiCaller
    {
        return ApiCaller::withoutKey(array_map(fn (PublicModel $model) => $model->modelId, $this->public->models()));
    }

    /**
     * Every model the caller can reach, described.
     *
     * @return array{data: list<array<string, mixed>>}
     */
    public function models(ApiCaller $caller): array
    {
        $view = CallerView::of($caller);

        return ['data' => array_map(fn (SchemaModel $model) => $this->models->describe($view, $model), $view->models())];
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    public function model(ApiCaller $caller, string $name): array
    {
        $view = CallerView::of($caller);

        return ['data' => $this->models->describe($view, $view->model($name))];
    }

    /**
     * One page of a model's entries.
     *
     * @param  array<string, mixed>  $query  Any of ListQuery::NAMES, as an app would send them.
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function entries(ApiCaller $caller, string $name, array $query = []): array
    {
        $view = CallerView::of($caller);
        $model = $view->model($name);
        $this->mustSee($caller, $model);
        $asked = $this->lists->read($query, $model);

        if ($asked['trashed'] && ! $caller->seesDrafts($model->id)) {
            throw self::lacks($caller, Ability::ENTRIES_VIEW, $model, '/query/trashed');
        }

        $page = $view->page($model, $asked['match'], $asked['sort'], $asked['cursor'], $asked['limit'], $asked['trashed']);

        return [
            'data' => $this->forms->present($view, $model, $page->rows, $asked['fields']),
            'next_cursor' => ListMark::write($page->nextCursor?->opaque, $asked['list']),
        ];
    }

    /**
     * @param  mixed  $fields  Names of the fields to give out, as in a list, or null for all of them.
     * @return array{data: array<string, mixed>}
     */
    public function entry(ApiCaller $caller, string $name, int $id, mixed $fields = null): array
    {
        $view = CallerView::of($caller);
        $model = $view->model($name);
        $this->mustSee($caller, $model);
        $only = ListQuery::fields($fields, $model);
        $entry = $this->entries->get($model, $id);

        if ($entry === null || ! $view->sees($model, $entry)) {
            throw Refusal::entryNotFound();
        }

        return ['data' => $this->forms->present($view, $model, [$entry], $only)[0]];
    }

    private function mustSee(ApiCaller $caller, SchemaModel $model): void
    {
        if (! $caller->sees($model->id) && ! $caller->seesDrafts($model->id)) {
            throw self::lacks($caller, KeyAbility::ENTRIES_VIEW_PUBLISHED, $model);
        }
    }

    /**
     * The refusal for a permission the caller doesn't hold on a model it can
     * reach. Without a key the answer is that it needs one.
     */
    public static function lacks(ApiCaller $caller, string $ability, SchemaModel $model, ?string $pointer = null): Refusal
    {
        $word = ModelForms::PERMISSIONS[$ability];

        return $caller->key === null
            ? Refusal::keyRequired()
            : Refusal::permission($word, "This key lacks the permission \"{$word}\" on {$model->label}.", $pointer);
    }
}
