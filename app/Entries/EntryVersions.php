<?php

namespace App\Entries;

use App\Models\EntryVersion;
use App\Models\SchemaModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The versions of an entry that later saves replaced, on the current site.
 */
final class EntryVersions
{
    /**
     * Keeps what an entry holds, just before a save changes it.
     *
     * A save that failed after this left a row behind with the same number,
     * so that row is written over.
     *
     * @param  array<string, mixed>  $values  What the entry holds, by field key.
     * @param  list<string>  $changed  The keys of the fields the save is about to change.
     */
    public function keep(SchemaModel $model, int $entryId, int $version, array $values, array $changed, ?int $userId, ?int $keyId, ?int $savedAt): void
    {
        $fields = [];
        $changedFields = [];

        foreach ($model->fields as $field) {
            $fields[$field->id] = ['label' => $field->label, 'type' => $field->type, 'value' => $values[$field->key] ?? null];

            if (in_array($field->key, $changed, true)) {
                $changedFields[$field->id] = $field->label;
            }
        }

        EntryVersion::query()->updateOrCreate(['entry_id' => $entryId, 'version' => $version], [
            'model_id' => $model->id,
            'fields' => $fields,
            'changed_fields' => $changedFields,
            'user_id' => $userId,
            'key_id' => $keyId,
            'saved_at' => $savedAt === null ? null : CarbonImmutable::createFromTimestamp($savedAt),
            'replaced_at' => CarbonImmutable::now(),
        ]);
    }

    public function find(SchemaModel $model, int $entryId, int $version): ?EntryVersion
    {
        return EntryVersion::query()
            ->where('model_id', $model->id)
            ->where('entry_id', $entryId)
            ->where('version', $version)
            ->first();
    }

    /**
     * The newest versions first, without the values they hold, which a list
     * has no use for and which can be long.
     *
     * @param  int|null  $before  Only versions older than this one.
     * @return Collection<int, EntryVersion>
     */
    public function newest(SchemaModel $model, int $entryId, int $limit, ?int $before = null): Collection
    {
        return EntryVersion::query()
            ->select(['id', 'entry_id', 'version', 'changed_fields', 'user_id', 'key_id', 'saved_at', 'replaced_at'])
            ->where('model_id', $model->id)
            ->where('entry_id', $entryId)
            ->when($before !== null, fn ($query) => $query->where('version', '<', $before))
            ->orderByDesc('version')
            ->limit($limit)
            ->get();
    }

    public function count(SchemaModel $model, int $entryId): int
    {
        return EntryVersion::query()->where('model_id', $model->id)->where('entry_id', $entryId)->count();
    }

    /**
     * @return int How many versions were removed.
     */
    public function forget(int $entryId): int
    {
        return (int) EntryVersion::query()->where('entry_id', $entryId)->delete();
    }
}
