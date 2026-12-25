<?php

namespace App\Entries;

use App\Blocks\BlockList;
use App\Models\EntryVersion;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\Schema\FieldTypes\FieldTypeRegistry;
use Illuminate\Support\Facades\Validator;
use StarDust\Read\Entry;

/**
 * Works out what an entry would hold after going back to an older version.
 *
 * The model, the files and the linked entries may have changed since, so each
 * old value goes through the checks a save makes. One that no longer passes
 * is left out and the field keeps what it holds now, which way an old version
 * can always be restored and never leaves an entry nobody can save.
 *
 * A page of blocks is one value, so a single refusal would lose all of it. The
 * blocks of the version count as held, since they were accepted for this entry.
 */
final class VersionRestorer
{
    /** The field was added after this version. */
    public const ADDED = 'added';

    /** It links to entries this account can't view. */
    public const HIDDEN = 'hidden';

    /** It decides whether visitors see the entry. */
    public const PUBLISHED = 'published';

    /** The old value no longer passes the checks. */
    public const REFUSED = 'refused';

    public function __construct(
        private readonly EntryManager $entries,
        private readonly EntryLinks $links,
        private readonly EntryChecks $checks,
        private readonly EntryFiles $files,
        private readonly FieldTypeRegistry $types,
        private readonly PublicAccess $access,
    ) {}

    /**
     * @return array{fields: array<string, mixed>, kept: array<string, string>, refusal: ?string} The values to save by field key, why each field that differs from the version keeps its value, and why nothing may be restored.
     */
    public function plan(SchemaModel $model, Entry $current, EntryVersion $version, User $user): array
    {
        $now = $this->entries->normalizeFields($model, $current->fields);
        $hidden = $this->links->hiddenKeys($model, $user);
        $published = $this->access->forModel($model)?->publishedField;
        $old = [];
        $kept = [];

        foreach ($model->fields as $field) {
            // A value of a type that isn't installed can't be checked, so
            // it stays as it is.
            if ($this->types->find($field->type) === null) {
                continue;
            }

            ['known' => $known, 'value' => $value] = $version->held($field);

            $reason = match (true) {
                ! $known => self::ADDED,
                in_array($field->key, $hidden, true) => self::HIDDEN,
                $field->id === $published => self::PUBLISHED,
                default => null,
            };

            if ($reason === null) {
                $old[$field->key] = $this->entries->submitted($field, $value);
            } else {
                $kept[$field->key] = $reason;
            }
        }

        $held = $this->held($model, $current, $version);

        foreach ($this->refused($model, $old, $held->fields) as $key) {
            unset($old[$key]);
            $kept[$key] = self::REFUSED;
        }

        $fields = [...$now, ...$this->entries->normalizeFields($model, $old)];

        // These look at the entry as a whole, so they come last.
        $checked = $this->checks->problems($model, $fields, $current, $user);
        $problems = [...$this->files->check($model, $fields, $held), ...$this->links->check($model, $fields, $current), ...EntryChecks::formErrors($checked)];

        foreach (array_keys($problems) as $name) {
            $key = explode('.', $name)[1] ?? '';

            if (array_key_exists($key, $old)) {
                $fields[$key] = $now[$key] ?? null;
                $kept[$key] = self::REFUSED;
            }
        }

        // A field that holds the same now as it did then has nothing to say.
        foreach ($model->fields as $field) {
            $then = $this->entries->normalizeFields($model, [$field->key => $version->held($field)['value']])[$field->key] ?? null;

            if (($now[$field->key] ?? null) === $then) {
                unset($kept[$field->key]);
            }
        }

        // A sentence about the whole entry can't be met by keeping one field.
        return ['fields' => $fields, 'kept' => $kept, 'refusal' => $checked[''][0] ?? null];
    }

    /**
     * The entry as it is now, with the version's blocks added to each blocks
     * field. They come last, so for an id in both the version's block counts.
     */
    private function held(SchemaModel $model, Entry $current, EntryVersion $version): Entry
    {
        $fields = $current->fields;

        foreach ($model->fields as $field) {
            if ($field->type === 'blocks') {
                $fields[$field->key] = [...BlockList::read($fields[$field->key] ?? null), ...BlockList::read($version->held($field)['value'])];
            }
        }

        return new Entry($current->id, $current->tenantId, $current->modelId, $fields, $current->createdAt, null);
    }

    /**
     * The keys whose old value a save would refuse.
     *
     * @param  array<string, mixed>  $values
     * @param  array<array-key, mixed>  $held  What the entry holds now.
     * @return list<string>
     */
    private function refused(SchemaModel $model, array $values, array $held): array
    {
        $rules = array_filter(
            $this->entries->rulesFor($model, $held),
            fn (string $name) => array_key_exists(explode('.', $name)[0], $values),
            ARRAY_FILTER_USE_KEY,
        );

        $failed = array_map(fn (string $name) => explode('.', $name)[0], Validator::make($values, $rules)->errors()->keys());

        return array_values(array_unique($failed));
    }
}
