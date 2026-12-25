<?php

namespace App\Api\Content;

use App\Api\Refusal;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Schema\FieldTypes\FieldTypeRegistry;
use App\StarDust\StarDustService;
use StarDust\Filter\Ast\FilterNode;
use StarDust\Filter\Ast\LeafNode;
use StarDust\Filter\Ast\NotNode;
use StarDust\Read\SortDirection;
use StarDust\Read\SortSpec;

/**
 * Reads what a caller asks of a list of entries: limit, cursor, sort, fields,
 * filter and trashed, as they come from a query. Code that calls from inside
 * may pass numbers and booleans as they are.
 */
final class ListQuery
{
    public const NAMES = ['limit', 'cursor', 'sort', 'fields', 'filter', 'trashed'];

    public const DEFAULT_LIMIT = 25;

    public const MOST = 100;

    private const MOST_CONDITIONS = 20;

    private const MOST_VALUES = 100;

    /** StarDust's name for each operator that compares with a value. */
    private const COMPARE = [
        'eq' => 'eq', 'not' => 'neq', 'gt' => 'gt', 'gte' => 'gte', 'lt' => 'lt', 'lte' => 'lte',
        'in' => 'in', 'not_in' => 'nin', 'starts_with' => 'prefix',
    ];

    private const ORDERED = ['number', 'range', 'datetime'];

    private const STARTS = ['text', 'email', 'url', 'select', 'radio', 'color', 'hidden'];

    public function __construct(
        private readonly StarDustService $stardust,
        private readonly FieldTypeRegistry $types,
        private readonly ValueForms $values,
    ) {}

    /**
     * @param  array<string, mixed>  $query
     * @return array{limit: int, cursor: string|null, list: string, sort: SortSpec|null, match: list<FilterNode>, fields: list<string>|null, trashed: bool}
     *
     * @throws Refusal
     */
    public function read(array $query, SchemaModel $model): array
    {
        foreach (array_keys($query) as $name) {
            if (! in_array($name, self::NAMES, true)) {
                throw Refusal::query((string) $name, "\"{$name}\" is not a name this address takes in the query.");
            }
        }

        $limit = self::limit($query['limit'] ?? null);
        $trashed = $this->flag($query['trashed'] ?? null) ?? throw Refusal::query('trashed', 'trashed is true or false.');
        $fields = self::fields($query['fields'] ?? null, $model);
        $filter = $query['filter'] ?? [];

        if (! is_array($filter)) {
            throw Refusal::query('filter', 'A filter names a field, as in filter[price][gte]=10.');
        }

        $sort = $this->sort($query['sort'] ?? null, $model);
        [$match, $conditions] = $this->filter($filter, $model);

        // What makes this list another one than the next.
        $list = (string) json_encode([$model->id, $trashed, $sort?->keyIdentity(), $sort?->direction->value, $conditions]);

        return [
            'limit' => $limit,
            'cursor' => isset($query['cursor']) ? ListMark::read($query['cursor'], $list) : null,
            'list' => $list,
            'sort' => $sort,
            'match' => $match,
            'fields' => $fields,
            'trashed' => $trashed,
        ];
    }

    public static function limit(mixed $limit): int
    {
        $limit ??= self::DEFAULT_LIMIT;
        $number = is_int($limit) || (is_string($limit) && ctype_digit($limit)) ? (int) $limit : 0;

        return $number >= 1 && $number <= self::MOST ? $number : throw Refusal::query('limit', 'limit is a whole number from 1 to '.self::MOST.'.');
    }

    /**
     * The names a caller asked for, or null for all of them.
     *
     * @return list<string>|null
     */
    public static function fields(mixed $names, SchemaModel $model): ?array
    {
        if ($names === null) {
            return null;
        }

        $names = is_string($names) ? array_map('trim', explode(',', $names)) : $names;

        if (! is_array($names) || $names === [] || ! array_is_list($names)) {
            throw Refusal::query('fields', 'fields holds names separated by commas, as in fields=title,price.');
        }

        $known = $model->fields->pluck('key')->all();

        foreach ($names as $name) {
            if (! in_array($name, $known, true)) {
                throw Refusal::query('fields', is_string($name) && $name !== '' ? "This model has no field \"{$name}\"." : 'fields holds an empty name.');
            }
        }

        return $names;
    }

    /**
     * Null for the default, newest first.
     */
    private function sort(mixed $sort, SchemaModel $model): ?SortSpec
    {
        if ($sort === null) {
            return null;
        }

        if (! is_string($sort)) {
            throw Refusal::query('sort', 'sort holds one name.');
        }

        $direction = str_starts_with($sort, '-') ? SortDirection::Desc : SortDirection::Asc;
        $name = $direction === SortDirection::Desc ? substr($sort, 1) : $sort;

        // Ids are handed out in the order entries are created, and the database
        // walks them without sorting anything.
        if ($name === 'created_at') {
            return SortSpec::byId($direction);
        }

        $field = $this->field($model, $name);
        $because = $this->unusable($model, $field);

        if ($because !== null) {
            throw Refusal::sort($because, self::explain($because, $name, 'sort'));
        }

        return SortSpec::byField($name, $direction);
    }

    /**
     * @param  array<array-key, mixed>  $filter
     * @return array{list<FilterNode>, list<string>}
     */
    private function filter(array $filter, SchemaModel $model): array
    {
        $match = [];
        $conditions = [];

        foreach ($filter as $name => $asked) {
            $name = (string) $name;
            $field = $this->field($model, $name);
            $because = $this->unusable($model, $field);

            if ($field === null || $because !== null) {
                throw Refusal::filter($because ?? 'unknown_field', self::explain($because ?? 'unknown_field', $name, 'filter'), $name);
            }

            foreach (is_array($asked) ? $asked : ['eq' => $asked] as $operator => $value) {
                if (count($match) === self::MOST_CONDITIONS) {
                    throw Refusal::filter('too_many', 'A list takes at most '.self::MOST_CONDITIONS.' conditions.');
                }

                $path = is_array($asked) ? [$name, $operator] : [$name];
                [$node, $said] = $this->condition($field, (string) $operator, $value, $path);
                $match[] = $node;
                $conditions[] = (string) json_encode([$name, $operator, $said]);
            }
        }

        // The same conditions in another order are the same list.
        sort($conditions);

        return [$match, $conditions];
    }

    /**
     * @param  list<string|int>  $path
     * @return array{FilterNode, mixed} The condition, and its value for telling two lists apart.
     */
    private function condition(SchemaField $field, string $operator, mixed $value, array $path): array
    {
        if (! $this->takes($field, $operator)) {
            throw Refusal::filter('operator', "\"{$operator}\" can't be used on \"{$field->key}\".", ...$path);
        }

        if ($operator === 'empty') {
            $empty = $this->flag($value ?? '') ?? throw Refusal::filter('value', 'empty is true or false.', ...$path);
            $filled = LeafNode::local($field->key, 'is_not_null', null);

            // Not "is null", since StarDust may keep no row at all for an entry
            // whose indexed fields are all empty.
            return [$empty ? new NotNode($filled) : $filled, $empty];
        }

        if ($field->type === 'checkbox') {
            $ticked = $this->flag($value ?? '') ?? throw Refusal::filter('value', "\"{$field->key}\" is true or false.", ...$path);
            $leaf = LeafNode::local($field->key, 'eq', 1);

            // A box nobody touched holds nothing, and counts as not ticked.
            return [$ticked ? $leaf : new NotNode($leaf), $ticked];
        }

        if ($operator === 'in' || $operator === 'not_in') {
            if (! is_array($value) || $value === [] || ! array_is_list($value)) {
                throw Refusal::filter('value', "{$operator} takes a list, as in filter[{$field->key}][{$operator}][]=...", ...$path);
            }

            if (count($value) > self::MOST_VALUES) {
                throw Refusal::filter('too_many', 'A list in a filter takes at most '.self::MOST_VALUES.' values.', ...$path);
            }

            $list = array_map(fn (mixed $item, int $position) => $this->value($field, $item, [...$path, $position]), $value, array_keys($value));

            return [LeafNode::local($field->key, self::COMPARE[$operator], $list), $list];
        }

        $value = $this->value($field, $value, $path);

        return [LeafNode::local($field->key, self::COMPARE[$operator], $value), $value];
    }

    private function takes(SchemaField $field, string $operator): bool
    {
        return match (true) {
            $field->type === 'checkbox' => $operator === 'eq',
            in_array($operator, ['gt', 'gte', 'lt', 'lte'], true) => in_array($field->type, self::ORDERED, true),
            $operator === 'starts_with' => in_array($field->type, self::STARTS, true),
            default => in_array($operator, ['eq', 'not', 'in', 'not_in', 'empty'], true),
        };
    }

    /**
     * @param  list<string|int>  $path
     */
    private function value(SchemaField $field, mixed $value, array $path): string|int|float
    {
        [$read, $hint] = $this->values->forFilter($field, $value);

        return $read ?? throw Refusal::filter('value', $value === '' || $value === null
            ? "An empty value is asked for with filter[{$field->key}][empty]=true."
            : "\"{$field->key}\" is compared with {$hint}.", ...$path);
    }

    private function field(SchemaModel $model, string $name): ?SchemaField
    {
        /** @var SchemaField|null */
        return $model->fields->firstWhere('key', $name);
    }

    /**
     * @return 'unknown_field'|'not_filterable'|'not_ready'|null
     */
    private function unusable(SchemaModel $model, ?SchemaField $field): ?string
    {
        if ($field === null) {
            return 'unknown_field';
        }

        $type = $this->types->find($field->type);

        if (! $field->filterable || $type === null || ! $type->canFilter($type->resolveSettings($field->settings ?? []))) {
            return 'not_filterable';
        }

        return in_array($field->key, $this->indexed($model), true) ? null : 'not_ready';
    }

    /**
     * The fields StarDust can filter by right now.
     *
     * @return list<string>
     */
    public function indexed(SchemaModel $model): array
    {
        // Asked once for a query that names several fields.
        return $this->remembered[$model->id] ??= array_values(array_map(
            fn ($field) => $field->name,
            $this->stardust->describeModel($model->stardust_model_id)?->indexedFields() ?? [],
        ));
    }

    /** @var array<int, list<string>> */
    private array $remembered = [];

    private static function explain(string $because, string $name, string $verb): string
    {
        return match ($because) {
            'unknown_field' => "This model has no field \"{$name}\".",
            'not_filterable' => "This site doesn't let anyone {$verb} by \"{$name}\". The model's description says which fields are filterable.",
            default => "\"{$name}\" was made filterable a moment ago and isn't ready yet. Try again in a few minutes.",
        };
    }

    private function flag(mixed $value): ?bool
    {
        return match ($value) {
            null, false, 'false' => false,
            true, 'true' => true,
            default => null,
        };
    }
}
