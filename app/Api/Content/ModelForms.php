<?php

namespace App\Api\Content;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\Blocks\BlockField;
use App\Blocks\BlocksRule;
use App\Blocks\BlockType;
use App\Blocks\BlockTypeRegistry;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Schema\FieldTypes\Core\RelationType;
use App\Schema\FieldTypes\Core\TextType;
use App\Schema\FieldTypes\FieldTypeRegistry;
use App\Schema\OptionsSource;
use App\Sites\CurrentSite;

/**
 * Models as the content API describes them, with what this caller may do, so
 * a program or an AI can learn the fields without anyone telling it.
 */
final class ModelForms
{
    /** The word an app reads for each permission on a model. */
    public const PERMISSIONS = [
        KeyAbility::ENTRIES_VIEW_PUBLISHED => 'see_published',
        Ability::ENTRIES_VIEW => 'see_all',
        Ability::ENTRIES_CREATE => 'create',
        Ability::ENTRIES_UPDATE => 'edit',
        Ability::ENTRIES_UPDATE_OWN => 'edit_own',
        Ability::ENTRIES_TRASH => 'trash',
        Ability::ENTRIES_TRASH_OWN => 'trash_own',
        Ability::ENTRIES_RESTORE => 'restore',
        Ability::ENTRIES_RESTORE_OWN => 'restore_own',
        Ability::ENTRIES_DELETE => 'delete',
        Ability::ENTRIES_DELETE_OWN => 'delete_own',
        Ability::ENTRIES_PUBLISH => 'publish',
    ];

    public function __construct(
        private readonly FieldTypeRegistry $types,
        private readonly ValueForms $values,
        private readonly ListQuery $lists,
        private readonly BlockTypeRegistry $blockTypes,
        private readonly CurrentSite $site,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function describe(CallerView $view, SchemaModel $model): array
    {
        $public = $view->public($model);
        $view->prepare(array_values(array_filter($model->fields->where('type', 'relation')->map(fn (SchemaField $field) => RelationType::target($field->settings)['model'])->all())));
        $indexed = $model->fields->contains('filterable', true) ? $this->lists->indexed($model) : [];

        return [
            'name' => $model->slug,
            'label' => $model->label,
            'public' => $public !== null,
            'published_field' => $public?->publishedField === null ? null : $model->fields->firstWhere('id', $public->publishedField)?->key,
            'permissions' => $this->permissions($view, $model),
            'fields' => $model->fields->map(fn (SchemaField $field) => $this->field($view, $model, $field, $indexed))->values()->all(),
        ];
    }

    /**
     * What the caller may do, without the narrower form of a permission it
     * holds in full.
     *
     * @return list<string>
     */
    private function permissions(CallerView $view, SchemaModel $model): array
    {
        $held = $view->caller->abilitiesOn($model->id);

        foreach (KeyAbility::narrower() as $full => $narrow) {
            if (in_array($full, $held, true)) {
                $held = array_diff($held, [$narrow]);
            }
        }

        return array_values(array_intersect_key(self::PERMISSIONS, array_flip($held)));
    }

    /**
     * @param  list<string>  $indexed
     * @return array<string, mixed>
     */
    private function field(CallerView $view, SchemaModel $model, SchemaField $field, array $indexed): array
    {
        $type = $this->types->find($field->type);
        $settings = $type?->resolveSettings($field->settings ?? []) ?? [];

        return [
            'name' => $field->key,
            'label' => $field->label,
            'type' => $field->type,
            'help' => $field->helper === '' ? null : $field->helper,
            'required' => $field->required,
            'multiple' => $this->values->several($field),
            'filterable' => $field->filterable && $type !== null && $type->canFilter($settings) && in_array($field->key, $indexed, true),
            'settings' => (object) $this->settings($view, $model, $field, $settings),
        ];
    }

    /**
     * Only what helps to read or fill in the field.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function settings(CallerView $view, SchemaModel $model, SchemaField $field, array $settings): array
    {
        return match ($field->type) {
            'text' => [
                'max_length' => min(self::number($settings['max_length'] ?? null) ?? TextType::MAX_LENGTH, TextType::MAX_LENGTH),
                ...$this->fillFrom($model, $field),
            ],
            'hidden' => ['max_length' => TextType::MAX_LENGTH],
            'email' => ['max_length' => 254],
            'url' => ['max_length' => 2048, 'own_site' => (bool) ($settings['own_site'] ?? false)],
            'number' => [
                'whole' => (bool) ($settings['whole'] ?? false),
                'min' => self::number($settings['min'] ?? null),
                'max' => self::number($settings['max'] ?? null),
                'step' => self::number($settings['step'] ?? null),
            ],
            'range' => [
                'min' => self::number($settings['min'] ?? null) ?? 0,
                'max' => self::number($settings['max'] ?? null) ?? 100,
                'step' => self::number($settings['step'] ?? null) ?? 1,
            ],
            'datetime' => ['date_only' => (bool) ($settings['date_only'] ?? false)],
            'select', 'radio', 'checkboxes' => ['options' => $this->options($settings['options'] ?? null)],
            'relation' => ['links_to' => $this->linkedName($view, $field)],
            'file' => ['accept' => array_values(array_filter((array) ($settings['accept'] ?? []), is_string(...)))],
            'code' => ['language' => (string) ($settings['language'] ?? 'plaintext')],
            'blocks' => [
                'max' => (int) ($settings['max'] ?? BlocksRule::MOST_BLOCKS),
                'types' => $this->blocks($view, $model, (array) ($settings['allowed'] ?? [])),
            ],
            default => [],
        };
    }

    /**
     * The blocks a caller can add to a blocks field, each value described as a
     * field is.
     *
     * @param  array<array-key, mixed>  $allowed  Empty for every kind.
     * @return list<array<string, mixed>>
     */
    private function blocks(CallerView $view, SchemaModel $model, array $allowed): array
    {
        $types = array_filter($this->blockTypes->offered($this->site->get()), fn (BlockType $type) => $allowed === [] || in_array($type->key(), $allowed, true));

        return array_values(array_map(fn (BlockType $type) => [
            'type' => $type->key(),
            'label' => $type->label(),
            'description' => $type->description(),
            'fields' => array_map(function (BlockField $inside) use ($view, $model) {
                $field = $inside->field();
                $settings = $this->types->get($inside->type)->resolveSettings($inside->settings);

                return [
                    'name' => $inside->key,
                    'label' => $inside->label,
                    'type' => $inside->type,
                    'help' => $inside->help,
                    'required' => $inside->required,
                    'multiple' => $this->values->several($field),
                    'settings' => (object) $this->settings($view, $model, $field, $settings),
                ];
            }, $type->fields()),
        ], $types));
    }

    /**
     * @return list<array{value: string, label: string}>|null
     */
    private function options(mixed $source): ?array
    {
        if (OptionsSource::staticValues($source) === null) {
            return null;
        }

        return array_values(array_map(fn (array $option) => ['value' => (string) $option['value'], 'label' => (string) ($option['label'] ?? $option['value'])], $source['options']));
    }

    /**
     * The field this one is made from when a new entry leaves it out, which
     * it then may even when it is required.
     *
     * @return array{fill_from?: string}
     */
    private function fillFrom(SchemaModel $model, SchemaField $field): array
    {
        $from = TextType::fillFrom($field->settings);
        $source = $from === null ? null : $model->fields->firstWhere('id', $from);

        return $source === null ? [] : ['fill_from' => $source->key];
    }

    private function linkedName(CallerView $view, SchemaField $field): ?string
    {
        $id = RelationType::target($field->settings)['model'];

        return $id !== null && $view->caller->reaches($id) ? $view->modelById($id)?->slug : null;
    }

    private static function number(mixed $value): int|float|null
    {
        return is_numeric($value) ? $value + 0 : null;
    }
}
