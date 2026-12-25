<?php

namespace App\Entries;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\Schema\FieldTypes\Core\RelationType;
use App\Schema\FieldTypes\FieldTypeRegistry;
use App\StarDust\StarDustService;
use StarDust\Filter\Ast\FilterNode;
use StarDust\Filter\Ast\LeafNode;
use StarDust\Filter\Ast\OrNode;
use StarDust\Read\SortDirection;
use StarDust\Read\SortSpec;
use StarDust\Schema\FieldDescription;

/**
 * Turns the address of an entry list into filters and an order. A choice or a checkbox is
 * matched by its value, a number or a date by a range, and a text by how it
 * begins.
 *
 * Anything the address names that can't be filtered on is left out, such as a
 * field that was removed since the address was bookmarked or one StarDust is
 * still indexing. The page shows the latter switched off.
 */
final class EntryList
{
    public const NEWEST = '-created_at';

    private const TEXT_LENGTH = 200;

    public function __construct(
        private readonly StarDustService $stardust,
        private readonly FieldTypeRegistry $types,
        private readonly PublicAccess $public,
        private readonly EntryManager $entries,
    ) {}

    /**
     * @param  array<array-key, mixed>  $query  The query string.
     * @param  list<string>  $hidden  Keys of fields this account may not see into.
     */
    public function read(SchemaModel $model, array $query, array $hidden = []): EntryListQuery
    {
        $described = $this->stardust->describeModel($model->stardust_model_id);
        $asked = is_array($query['f'] ?? null) ? $query['f'] : [];
        $publishedId = $this->public->forModel($model)?->publishedField;
        $publishedKey = null;
        $stateWaits = false;
        $match = [];
        $fields = [];
        $values = [];
        $sortable = [];

        foreach ($model->fields as $field) {
            $stored = $described?->field($field->key);

            if ($field->id === $publishedId) {
                $publishedKey = $field->key;
                $stateWaits = ! ($stored->isIndexed ?? false);
            }

            $kind = in_array($field->key, $hidden, true) ? null : $this->kind($field, $stored);

            if ($kind === null) {
                continue;
            }

            $waiting = ! ($stored->isIndexed ?? false);

            // A link would order by the id of what it points at, which reads
            // as no order at all.
            if (! $waiting && $kind !== 'link' && $field->key !== 'created_at') {
                $sortable[] = $field->key;
            }

            $given = $waiting ? null : $this->clean($kind, $field, $stored, $asked[$field->key] ?? null);

            if ($given !== null) {
                $values[$field->key] = $given;
                array_push($match, ...$this->nodes($kind, $field->key, $stored, $given));
            }

            $fields[] = [
                'key' => $field->key,
                'label' => $field->label,
                'kind' => $kind,
                'waiting' => $waiting,
                ...($kind === 'choice' ? ['options' => $this->options($field)] : []),
                ...($kind === 'link' ? ['link' => $this->link($field, $given)] : []),
            ];
        }

        $state = $query['state'] ?? null;
        $state = $publishedKey !== null && ! $stateWaits && in_array($state, ['draft', 'published'], true) ? $state : null;

        if ($state !== null) {
            $match[] = $state === 'published' ? LeafNode::local($publishedKey, 'eq', 1) : $this->unticked($publishedKey);
        }

        [$sort, $spec] = $this->order($query['sort'] ?? null, $sortable);

        return new EntryListQuery($match, $fields, $values, $state, $publishedKey, $stateWaits, $sortable, $sort, $spec);
    }

    /**
     * The order asked for, as the address names it: a field or `created_at`,
     * with a minus in front for descending. Anything else is newest first.
     *
     * @param  list<string>  $sortable
     * @return array{string, SortSpec|null}
     */
    private function order(mixed $asked, array $sortable): array
    {
        if (is_string($asked) && $asked !== self::NEWEST) {
            $direction = str_starts_with($asked, '-') ? SortDirection::Desc : SortDirection::Asc;
            $name = $direction === SortDirection::Desc ? substr($asked, 1) : $asked;

            // Ids are handed out in the order entries are created.
            if ($name === 'created_at') {
                return [$asked, SortSpec::byId($direction)];
            }

            if (in_array($name, $sortable, true)) {
                return [$asked, SortSpec::byField($name, $direction)];
            }
        }

        return [self::NEWEST, null];
    }

    /**
     * How the field is filtered on, or null when it can't be.
     */
    private function kind(SchemaField $field, ?FieldDescription $stored): ?string
    {
        $type = $this->types->find($field->type);

        if ($stored === null || $type === null || ! $field->filterable || ! $type->canFilter($type->resolveSettings($field->settings ?? []))) {
            return null;
        }

        if ($field->type === 'relation') {
            $link = RelationType::target($field->settings);

            return $link['model'] !== null && $link['label_field'] !== null ? 'link' : null;
        }

        return match (true) {
            $field->type === 'checkbox' => 'boolean',
            $stored->declaredType === 'datetime' => 'date',
            $stored->declaredType === 'int', $stored->declaredType === 'numeric' => 'number',
            in_array($field->type, ['select', 'radio'], true) && $this->options($field) !== [] => 'choice',
            default => 'text',
        };
    }

    /**
     * The asked value in the shape the page keeps it, or null when it asks
     * for nothing StarDust would accept.
     *
     * @return string|array<string, string>|null
     */
    private function clean(string $kind, SchemaField $field, FieldDescription $stored, mixed $value): string|array|null
    {
        if ($kind === 'number' || $kind === 'date') {
            $range = [];

            foreach (['from', 'to'] as $end) {
                $bound = is_array($value) ? ($value[$end] ?? null) : null;

                if (is_string($bound) && $this->isBound($kind, $bound)) {
                    $range[$end] = $bound;
                }
            }

            return $range === [] ? null : $range;
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        return match ($kind) {
            'boolean' => in_array($value, ['yes', 'no'], true) ? $value : null,
            'link' => ctype_digit($value) && (int) $value > 0 ? $value : null,
            default => mb_substr($value, 0, self::TEXT_LENGTH),
        };
    }

    private function isBound(string $kind, string $bound): bool
    {
        if ($kind === 'date') {
            return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $bound, $part) === 1
                && checkdate((int) $part[2], (int) $part[3], (int) $part[1]);
        }

        // Beyond this a whole number no longer survives the conversion.
        return is_numeric($bound) && abs((float) $bound) < 1.0e15;
    }

    /**
     * @param  string|array<string, string>  $value
     * @return list<FilterNode>
     */
    private function nodes(string $kind, string $key, FieldDescription $stored, string|array $value): array
    {
        if (is_array($value)) {
            $nodes = [];

            foreach ($value as $end => $bound) {
                $nodes[] = LeafNode::local($key, $end === 'from' ? 'gte' : 'lte', $this->bound($kind, $stored, $end, $bound));
            }

            return $nodes;
        }

        return [match ($kind) {
            'boolean' => $value === 'yes' ? LeafNode::local($key, 'eq', 1) : $this->unticked($key),
            'link' => LeafNode::local($key, 'eq', (int) $value),
            'choice' => LeafNode::local($key, 'eq', $value),
            default => LeafNode::local($key, 'prefix', $value),
        }];
    }

    private function bound(string $kind, FieldDescription $stored, string $end, string $bound): string|int|float
    {
        if ($kind === 'date') {
            // Dates are stored in UTC, and both ends of a range are included.
            return $bound.($end === 'from' ? 'T00:00:00Z' : 'T23:59:59Z');
        }

        if ($stored->declaredType === 'int') {
            return (int) ($end === 'from' ? ceil((float) $bound) : floor((float) $bound));
        }

        return (float) $bound;
    }

    /**
     * A box nobody ticked holds 0, or nothing on an entry older than its
     * field.
     */
    private function unticked(string $key): OrNode
    {
        return new OrNode([LeafNode::local($key, 'eq', 0), LeafNode::local($key, 'is_null', null)]);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function options(SchemaField $field): array
    {
        $source = $field->settings['options'] ?? null;

        if (! is_array($source) || ($source['kind'] ?? null) !== 'static' || ! is_array($source['options'] ?? null)) {
            return [];
        }

        $options = [];

        foreach ($source['options'] as $option) {
            $value = (string) ($option['value'] ?? '');

            if ($value !== '') {
                $options[] = ['value' => $value, 'label' => (string) ($option['label'] ?? $value)];
            }
        }

        return $options;
    }

    /**
     * What the entry picker needs, and the name of the entry filtered by.
     *
     * @return array{model_id: int, label_field: string, text: string|null}
     */
    private function link(SchemaField $field, mixed $chosen): array
    {
        $link = RelationType::target($field->settings);
        $text = null;

        if (is_string($chosen)) {
            $target = SchemaModel::query()->with('fields')->find($link['model']);
            $entry = $target === null || $target->isDeleting() ? null : $this->entries->get($target, (int) $chosen);
            $labelKey = $target?->fields->firstWhere('id', $link['label_field'])?->key;
            $text = $entry === null ? "Entry {$chosen}" : EntryLinks::text($entry, $labelKey);
        }

        return ['model_id' => (int) $link['model'], 'label_field' => (string) $link['label_field'], 'text' => $text];
    }
}
