<?php

namespace App\Api\Content;

use App\Blocks\BlockList;
use App\Blocks\FieldFiles;
use App\Entries\EntryManager;
use App\Files\File;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Schema\FieldTypes\Core\RelationType;
use Illuminate\Support\Collection;
use StarDust\Read\Entry;

/**
 * Entries as the content API gives them out. The names of linked entries and
 * the details of files are read once for all the entries together, so a page
 * costs one read for each linked model and one for the files.
 */
final class EntryForms
{
    public function __construct(
        private readonly EntryManager $entries,
        private readonly ValueForms $values,
        private readonly FileForms $files,
    ) {}

    /**
     * @param  list<Entry>  $entries
     * @param  list<string>|null  $only  Names of the fields to give out, or null for all of them.
     * @return list<array<string, mixed>>
     */
    public function present(CallerView $view, SchemaModel $model, array $entries, ?array $only = null): array
    {
        /** @var Collection<int, SchemaField> $fields */
        $fields = $only === null ? $model->fields : $model->fields->whereIn('key', $only)->values();
        $seen = array_values(array_filter($entries, fn (Entry $entry) => $view->sees($model, $entry)));
        $drafts = $view->caller->seesDrafts($model->id);
        $labels = $this->labels($view, $fields, $seen);
        $files = $this->files($fields, $seen, $drafts);

        return array_map(function (Entry $entry) use ($view, $model, $fields, $labels, $files, $drafts) {
            $form = $this->envelope($view, $model, $entry);

            // Written by a key that can't read it back.
            if (! $view->sees($model, $entry)) {
                return $form;
            }

            $values = [];

            foreach ($fields as $field) {
                $values[$field->key] = $this->values->out($field, $this->held($field, $entry, $drafts), $labels[$field->key] ?? [], $files);
            }

            return [...$form, 'fields' => (object) $values];
        }, $entries);
    }

    /**
     * What the entry holds in a field, as far as the caller gets it. A hidden
     * block is for those who see drafts.
     */
    private function held(SchemaField $field, Entry $entry, bool $drafts): mixed
    {
        $value = $entry->fields[$field->key] ?? null;

        return $field->type === 'blocks' && ! $drafts ? BlockList::visible($value) : $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function envelope(CallerView $view, SchemaModel $model, Entry $entry): array
    {
        $created = Moment::write($entry->createdAt);
        $saved = $this->entries->savedAt($entry);
        $version = $this->entries->version($entry);
        $trashed = $this->entries->trashedAt($entry);

        return [
            'id' => $entry->id,
            'model' => $model->slug,
            'published' => $view->isPublished($model, $entry),
            'created_at' => $created,
            // Two clocks write the two times, so a new entry gets one of them.
            'updated_at' => match (true) {
                $saved === null => null,
                $version === 1 => $created,
                default => Moment::write($saved),
            },
            'trashed_at' => $trashed === null ? null : Moment::write($trashed),
            'version' => $version,
        ];
    }

    /**
     * The name of each linked entry the caller may see, by field and then id.
     * One it may not see is missing, whatever the reason, so nothing tells a
     * draft from an entry that is gone.
     *
     * @param  Collection<int, SchemaField>  $fields
     * @param  list<Entry>  $entries
     * @return array<string, array<int, string|null>>
     */
    private function labels(CallerView $view, Collection $fields, array $entries): array
    {
        $links = [];
        $wanted = [];

        foreach ($fields->where('type', 'relation') as $field) {
            $link = RelationType::target($field->settings);

            if ($link['model'] === null) {
                continue;
            }

            foreach ($entries as $entry) {
                foreach (RelationType::ids($entry->fields[$field->key] ?? null) as $id) {
                    $links[$field->key] = $link;
                    $wanted[$link['model']][$id] = $id;
                }
            }
        }

        $view->prepare(array_keys($wanted));
        $found = [];

        foreach ($wanted as $modelId => $ids) {
            $target = $view->modelById($modelId);

            if ($target !== null && $view->looksInto($target)) {
                $found[$modelId] = array_filter(
                    $this->entries->getMany($target, array_values($ids)),
                    fn (Entry $linked) => ! $this->entries->isTrashed($linked) && $view->sees($target, $linked),
                );
            }
        }

        $labels = [];

        foreach ($links as $key => ['model' => $modelId, 'label_field' => $labelField]) {
            /** @var SchemaField|null $naming */
            $naming = $view->modelById((int) $modelId)?->fields->firstWhere('id', $labelField);

            foreach ($naming === null ? [] : ($found[$modelId] ?? []) as $id => $linked) {
                $labels[$key][$id] = $this->values->label($naming, $linked->fields[$naming->key] ?? null);
            }
        }

        return $labels;
    }

    /**
     * @param  Collection<int, SchemaField>  $fields
     * @param  list<Entry>  $entries
     * @return array<string, array<string, mixed>> By lowercase uuid.
     */
    private function files(Collection $fields, array $entries, bool $drafts): array
    {
        $ids = [];

        foreach ($fields as $field) {
            foreach ($entries as $entry) {
                $ids = [...$ids, ...FieldFiles::ids($field, $this->held($field, $entry, $drafts))];
            }
        }

        if ($ids === []) {
            return [];
        }

        $files = [];

        foreach (File::query()->whereIn('uuid', array_unique($ids))->get() as $file) {
            $files[strtolower($file->uuid)] = $this->files->inEntry($file);
        }

        return $files;
    }
}
