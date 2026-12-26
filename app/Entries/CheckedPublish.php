<?php

namespace App\Entries;

use App\Models\SchemaModel;
use App\Models\User;
use App\Schema\FieldTypes\FieldTypeRegistry;
use App\Schema\SchemaManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Validator;
use StarDust\Exception\EntryNotFoundException;
use StarDust\Exception\UncoercibleSlotValueException;
use StarDust\Read\Entry;

/**
 * Ticks or unticks the published box of one entry for a person, after what a
 * save of its form would ask. Nothing else of the entry changes.
 */
final class CheckedPublish
{
    private const CHANGED = 'Someone changed it after you opened the list. Look at it, then try again.';

    public function __construct(
        private readonly EntryManager $entries,
        private readonly EntryChecks $checks,
        private readonly CheckedWrites $writes,
        private readonly EntryLinks $links,
        private readonly FieldTypeRegistry $types,
        private readonly SchemaManager $schema,
    ) {}

    /**
     * @param  string  $box  The key of the model's published box.
     * @param  int  $version  The version the person saw.
     * @return string|null Why nothing was saved, or null when it was.
     *
     * @throws LockTimeoutException when somebody else keeps the entry or its model.
     */
    public function set(SchemaModel $model, int $entryId, string $box, bool $published, int $version, User $by): ?string
    {
        return $this->writes->run($model, function () use ($model, $entryId, $box, $published, $version, $by) {
            // The box may go by another name in StarDust just now.
            if ($this->schema->outOfStep($model)) {
                return "The last change to this model didn't finish. Open the model builder and finish it, then try again.";
            }

            $entry = $this->entries->get($model, $entryId);

            if ($entry === null) {
                return 'It is no longer there.';
            }

            if ($this->entries->isTrashed($entry)) {
                return 'It is in the trash.';
            }

            if (((int) ($entry->fields[$box] ?? 0) === 1) === $published) {
                return $published ? 'It is already published.' : 'It is not published.';
            }

            if ($this->entries->version($entry) !== $version) {
                return self::CHANGED;
            }

            $fields = [...$this->entries->normalizeFields($model, $entry->fields), $box => $published ? 1 : 0];
            $problem = $this->problem($model, $entry, $fields, $by);

            if ($problem !== null) {
                return $problem;
            }

            try {
                $this->entries->update($model, $entryId, $fields, $by->id, $version);
            } catch (EntryChangedException) {
                return self::CHANGED;
            } catch (EntryNotFoundException) {
                return 'It is no longer there.';
            } catch (UncoercibleSlotValueException) {
                return "One of its values doesn't fit its field.";
            }

            return null;
        });
    }

    /**
     * The first thing the form would say on saving. It doesn't ask about files
     * and links the entry holds already, and this adds none, so what is left
     * is the rules of the fields and the entry checks.
     *
     * @param  array<string, mixed>  $fields  The whole entry as it would be saved.
     */
    private function problem(SchemaModel $model, Entry $entry, array $fields, User $by): ?string
    {
        // As on the form, a link this account can't see and a field whose
        // module is off keep their values and are not checked.
        $hidden = $this->links->hiddenKeys($model, $by);
        $values = [];

        foreach ($model->fields as $field) {
            if (! in_array($field->key, $hidden, true) && $this->types->has($field->type)) {
                $values[$field->key] = $this->entries->submitted($field, $fields[$field->key] ?? null);
            }
        }

        $rules = array_filter(
            $this->entries->rulesFor($model, $entry->fields),
            fn (string $path) => array_key_exists(explode('.', $path)[0], $values),
            ARRAY_FILTER_USE_KEY,
        );
        $labels = $model->fields->pluck('label', 'key');
        $names = [];

        foreach (array_keys($rules) as $path) {
            $names[$path] = (string) $labels[explode('.', $path)[0]];
        }

        $wrong = Validator::make($values, $rules, [], $names)->errors();

        if ($wrong->isNotEmpty()) {
            return $wrong->first();
        }

        foreach ($this->checks->problems($model, $fields, $entry, $by) as $key => $sentences) {
            // A check's sentence doesn't always say which field it means.
            return $key === '' ? $sentences[0] : "{$labels[$key]}: {$sentences[0]}";
        }

        return null;
    }
}
