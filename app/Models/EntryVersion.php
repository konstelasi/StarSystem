<?php

namespace App\Models;

use App\Sites\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * What an entry held from one save until the next, kept when the next save
 * replaced it. The entry's latest version is the entry itself and has no row.
 *
 * Values belong to a field's id, so a renamed field still finds them. The
 * label and type it had are kept beside each value, for a field that is gone.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $model_id
 * @property int $entry_id
 * @property int $version
 * @property array<string, array{label: string, type: string, value: mixed}> $fields
 * @property array<string, string> $changed_fields The labels of the fields the next save changed, by field id.
 * @property int|null $user_id
 * @property int|null $key_id
 * @property CarbonImmutable|null $saved_at Null when it was saved before versions were kept.
 * @property CarbonImmutable $replaced_at
 */
class EntryVersion extends Model
{
    use BelongsToSite;

    public $timestamps = false;

    protected $table = 'ss_entry_versions';

    protected $fillable = ['model_id', 'entry_id', 'version', 'fields', 'changed_fields', 'user_id', 'key_id', 'saved_at', 'replaced_at'];

    protected function casts(): array
    {
        return [
            'entry_id' => 'integer',
            'version' => 'integer',
            'fields' => 'array',
            'changed_fields' => 'array',
            'user_id' => 'integer',
            'key_id' => 'integer',
            'saved_at' => 'datetime',
            'replaced_at' => 'datetime',
        ];
    }

    /**
     * What a field held, and whether this version knew the field at all.
     *
     * @return array{known: bool, value: mixed}
     */
    public function held(SchemaField $field): array
    {
        return ['known' => isset($this->fields[$field->id]), 'value' => $this->fields[$field->id]['value'] ?? null];
    }
}
