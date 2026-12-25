<?php

namespace App\AiApps\Tools;

use App\AiApps\SiteAddress;
use App\Api\ApiCaller;
use App\Api\Content\CallerView;
use App\Api\Content\ContentFiles;
use App\Api\Content\ContentReader;
use App\Api\Refusal;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Sites\CurrentSite;

/**
 * The tools that change nothing. The parameters of each method are the
 * arguments of the tool by name, already checked against its schema.
 */
final class ReadingTools
{
    /** How many entries one search looks through before it answers. */
    private const SEARCHED = 300;

    private const BATCH = 25;

    /** What no tool does, so an app isn't told that it may. */
    private const NO_TOOL = ['restore', 'restore_own', 'delete', 'delete_own'];

    public function __construct(
        private readonly ApiCaller $caller,
        private readonly SiteAddress $address,
        private readonly ContentReader $reader,
        private readonly ContentFiles $files,
        private readonly CurrentSite $site,
        private readonly BlockTexts $blockTexts,
    ) {}

    /**
     * @param  list<string>|null  $models
     * @return array<string, mixed>
     */
    public function describeSite(?array $models = null): array
    {
        $zone = config()->string('app.timezone');

        return ['site_content' => [
            'site' => [
                'name' => $this->site->get()->name,
                'url' => $this->address->root,
                'time_zone' => $zone,
                'now' => now($zone)->toIso8601String(),
            ],
            'models' => $models === null
                ? array_map($this->inShort(...), $this->reader->models($this->caller)['data'])
                : array_map($this->inFull(...), $models, array_keys($models)),
        ]];
    }

    /**
     * @param  list<array{field: string, operator: string, value: mixed}>  $where
     * @param  list<string>|null  $fields
     * @return array<string, mixed>
     */
    public function findEntries(string $model, ?string $text = null, array $where = [], ?string $sort = null, ?array $fields = null, int $limit = 10, ?string $cursor = null): array
    {
        if ($text !== null && $sort !== null) {
            throw Refusal::query('sort', '"sort" can not be used together with "text".');
        }

        $query = array_filter(['filter' => $this->filter($where), 'sort' => $sort, 'cursor' => $cursor], fn ($value) => $value !== null);

        $found = $text === null
            ? $this->reader->entries($this->caller, $model, [...$query, 'limit' => $limit, ...($fields === null ? [] : ['fields' => $fields])])
            : $this->search($model, $text, $query, $fields, $limit);

        $described = $this->model($model);
        $data = array_map(fn (array $entry) => isset($entry['fields'])
            ? [...$entry, 'fields' => (object) $this->blockTexts->inWords($described, (array) $entry['fields'])]
            : $entry, $found['data']);
        [$entries, $cut] = Texts::list($data, array_values($described->fields->where('type', 'rich_text')->pluck('key')->all()));

        return [
            ...($cut === [] ? [] : ['cut' => $cut]),
            'next_cursor' => $found['next_cursor'],
            ...(isset($found['looked_at']) ? ['looked_at' => $found['looked_at']] : []),
            'site_content' => array_map(fn (array $entry) => [...$entry, 'review_url' => $this->address->review($described->id, $entry['id'])], $entries),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function readEntry(string $model, int $id, ?string $field = null, ?int $from = null): array
    {
        if ($from !== null && $field === null) {
            throw Refusal::malformed('"from" needs "field", the name of the text to go on with.', ToolArguments::at('field'));
        }

        // One text inside a block is asked for by a name of its own.
        $inside = $field === null ? null : BlockTexts::split($field);
        $entry = $this->reader->entry($this->caller, $model, $id, $field === null ? null : [$inside['field'] ?? $field])['data'];
        $described = $this->model($model);
        $fields = (array) $entry['fields'];

        if ($inside !== null) {
            $fields = [$field => $this->blockTexts->find($described, $fields, (string) $field, ToolArguments::at('field'))];
        }

        if (($from ?? 0) > 0 && ! is_string($fields[$field] ?? null)) {
            throw Refusal::malformed("\"{$field}\" holds no text, so it doesn't come in parts.", ToolArguments::at('from'));
        }

        [$fields, $cut] = $this->blockTexts->parts($described, $fields, $from ?? 0);

        return [
            'review_url' => $this->address->review($described->id, $id),
            ...($cut === [] ? [] : ['cut' => $cut]),
            'site_content' => [...$entry, 'fields' => (object) $fields],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function findFiles(?string $text = null, ?string $kind = null, int $limit = 20, ?string $cursor = null): array
    {
        $found = $this->files->list($this->caller, array_filter(['kind' => $kind, 'limit' => $limit, 'cursor' => $cursor], fn ($value) => $value !== null), $text);

        return ['next_cursor' => $found['next_cursor'], 'site_content' => $found['data']];
    }

    /**
     * Looks for the words in the newest entries, a batch at a time. Hosts we
     * run on have no search index to ask, so it stops after a while and the
     * cursor goes on from there.
     *
     * @param  array<string, mixed>  $query
     * @param  list<string>|null  $fields
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null, looked_at: int}
     */
    private function search(string $name, string $text, array $query, ?array $fields, int $limit): array
    {
        $words = array_values(array_filter(preg_split('/\s+/u', mb_strtolower($text)) ?: []));

        if ($words === []) {
            throw Refusal::malformed('"text" holds no words.', ToolArguments::at('text'));
        }

        $model = $this->model($name);
        $rich = $model->fields->where('type', 'rich_text')->map(fn (SchemaField $field) => $field->key)->all();
        $this->mustHave($model, $fields);

        $found = [];
        $lookedAt = 0;

        do {
            $page = $this->reader->entries($this->caller, $name, [...$query, 'limit' => self::BATCH]);
            $lookedAt += count($page['data']);
            $query['cursor'] = $page['next_cursor'];

            foreach ($page['data'] as $entry) {
                $values = (array) $entry['fields'];

                if (self::holds($this->blockTexts->searchable($model, $values), array_values($rich), $words)) {
                    $found[] = $fields === null ? $entry : [...$entry, 'fields' => (object) array_intersect_key($values, array_flip($fields))];
                }
            }
        } while ($query['cursor'] !== null && count($found) < $limit && $lookedAt < self::SEARCHED);

        return ['data' => $found, 'next_cursor' => $query['cursor'], 'looked_at' => $lookedAt];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $rich
     * @param  list<string>  $words
     */
    private static function holds(array $values, array $rich, array $words): bool
    {
        $texts = [];

        foreach ($values as $name => $value) {
            $value = in_array($name, $rich, true) && is_string($value) ? Texts::plain($value) : $value;
            $value = is_array($value) ? $value : [$value];

            array_walk_recursive($value, function (mixed $text) use (&$texts) {
                if (is_string($text)) {
                    $texts[] = $text;
                }
            });
        }

        $all = mb_strtolower(implode("\n", $texts));

        foreach ($words as $word) {
            if (! str_contains($all, $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{field: string, operator: string, value: mixed}>  $where
     * @return array<string, array<string, mixed>>|null The conditions as the content API takes them.
     */
    private function filter(array $where): ?array
    {
        $filter = [];

        foreach ($where as $n => ['field' => $field, 'operator' => $operator, 'value' => $value]) {
            if (isset($filter[$field][$operator])) {
                throw Refusal::malformed("\"{$operator}\" is used twice on \"{$field}\". Use \"in\" or \"not_in\" with a list.", ToolArguments::at('where', $n));
            }

            $filter[$field][$operator] = $value;
        }

        return $filter === [] ? null : $filter;
    }

    /**
     * @param  list<string>|null  $fields
     */
    private function mustHave(SchemaModel $model, ?array $fields): void
    {
        foreach ($fields ?? [] as $n => $name) {
            if (! $model->fields->contains('key', $name)) {
                throw Refusal::malformed("This model has no field \"{$name}\".", ToolArguments::at('fields', $n));
            }
        }
    }

    private function model(string $name): SchemaModel
    {
        return CallerView::of($this->caller)->model($name);
    }

    /**
     * @param  array<string, mixed>  $model
     * @return array<string, mixed>
     */
    private function inShort(array $model): array
    {
        return [
            'name' => $model['name'],
            'label' => $model['label'],
            'public' => $model['public'],
            'permissions' => $this->permissions($model),
            'field_names' => array_column($model['fields'], 'name'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function inFull(string $name, int $n): array
    {
        try {
            $model = $this->reader->model($this->caller, $name)['data'];
        } catch (Refusal $e) {
            throw new Refusal($e->reason, $e->status, $e->getMessage(), ToolArguments::at('models', $n), $e->details);
        }

        return [...$model, 'permissions' => $this->permissions($model)];
    }

    /**
     * @param  array<string, mixed>  $model
     * @return list<string>
     */
    private function permissions(array $model): array
    {
        return array_values(array_diff($model['permissions'], self::NO_TOOL));
    }
}
