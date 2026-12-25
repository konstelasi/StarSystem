<?php

namespace App\Entries;

use App\Blocks\BlockTypeRegistry;
use App\Models\SchemaModel;
use App\Schema\FieldTypes\FieldTypeRegistry;
use App\Schema\FieldTypes\MissingTypes;
use App\Sites\CurrentSite;

/**
 * What the fields of the entry form need to draw themselves, on the page of a
 * new entry and of an existing one.
 */
final class EntryFormProps
{
    public function __construct(
        private readonly FieldTypeRegistry $types,
        private readonly MissingTypes $missing,
        private readonly CurrentSite $site,
        private readonly BlockTypeRegistry $blocks,
    ) {}

    /**
     * @return array{fieldComponents: object, missingModules: object, siteTimezone: string, blockTypes: list<array<string, mixed>>}
     */
    public function for(SchemaModel $model): array
    {
        return [
            'fieldComponents' => (object) $this->types->components(),
            'missingModules' => (object) $this->missing->modules($model->fields),
            'siteTimezone' => $this->site->get()->timezone,
            'blockTypes' => $model->fields->contains('type', 'blocks') ? $this->blocks->forForm($this->site->get()) : [],
        ];
    }
}
