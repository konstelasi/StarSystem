<?php

namespace App\Api\Content;

use App\Api\Refusal;
use App\Blocks\BlockList;
use App\Blocks\BlocksRule;
use App\Entries\AddressFill;
use App\Entries\EntryChecks;
use App\Entries\EntryFiles;
use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublishRefusal;
use App\PublicAccess\PublishRule;
use App\Schema\FieldTypes\Core\RelationType;
use App\Schema\FieldTypes\FieldTypeRegistry;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use StarDust\Read\Entry;

/**
 * Checks the values an app sends for an entry and turns them into what is
 * stored. The rules are the ones of the admin's form. What differs is that
 * JSON has types, so a number in quotes is refused, and that every message
 * names the place in the request it is about.
 */
final class EntryInput
{
    /** Said the same in every language of the admin, for whoever builds the app. */
    private const MESSAGES = [
        'required' => ':attribute is required.',
        'accepted' => ':attribute must be true.',
        'boolean' => ':attribute must be true or false.',
        'string' => ':attribute must be text.',
        'array' => ':attribute must be a list.',
        'list' => ':attribute must be a list.',
        'numeric' => ':attribute must be a number.',
        'integer' => ':attribute must be a whole number.',
        'email' => ':attribute must be an email address.',
        'url' => ':attribute must be a web address, such as https://example.com.',
        'regex' => ":attribute doesn't have the right form.",
        'in' => ':attribute must be one of its options.',
        'date' => ':attribute must be a date and time.',
        'date_format' => ':attribute must be a date such as 2026-12-31.',
        'min' => ['numeric' => ':attribute must be at least :min.', 'string' => ':attribute must have at least :min characters.', 'array' => ':attribute must have at least :min values.'],
        'max' => ['numeric' => ':attribute must be at most :max.', 'string' => ':attribute may have at most :max characters.', 'array' => ':attribute may have at most :max values.'],
        'between' => ['numeric' => ':attribute must be from :min to :max.', 'string' => ':attribute must have :min to :max characters.', 'array' => ':attribute must have :min to :max values.'],
    ];

    public function __construct(
        private readonly EntryManager $entries,
        private readonly ValueForms $values,
        private readonly EntryChecks $checks,
        private readonly EntryFiles $files,
        private readonly PublishRule $publishing,
        private readonly FieldTypeRegistry $types,
        private readonly BlockList $blocks,
    ) {}

    /**
     * Every value of the entry as it will be stored, with what was sent on top
     * of what $stored holds.
     *
     * @param  array<array-key, mixed>  $sent  By field name.
     * @param  Entry|null  $stored  Null for a new entry.
     * @param  bool  $proposal  Whether a person decides on these values before they are saved. Whether
     *                          publishing and the entry checks allow them is asked then, of that person.
     * @return array<string, mixed>
     *
     * @throws Refusal
     */
    public function read(CallerView $view, SchemaModel $model, array $sent, ?Entry $stored, User $by, bool $proposal = false): array
    {
        $kept = $stored === null ? [] : $this->entries->normalizeFields($model, Arr::only($stored->fields, $model->fields->pluck('key')->all()));
        $errors = [];
        $given = [];

        foreach ($sent as $name => $value) {
            $field = $model->fields->firstWhere('key', (string) $name);

            if ($field === null) {
                $errors[] = self::error([$name], "This model has no field \"{$name}\".");

                continue;
            }

            // Nothing can check it without the module that adds the type.
            if (! $this->types->has($field->type) && $value != ($stored?->fields[$field->key] ?? null)) {
                $errors[] = self::error([$field->key], "{$field->label} comes from a module that is turned off, so it can't be changed.");

                continue;
            }

            [$read, $wrong] = $this->values->in($field, $value);

            // A block of a kind the site doesn't have is read without its values.
            if ($field->type === 'blocks' && is_array($read)) {
                $read = $this->blocks->keep($read, $stored?->fields[$field->key] ?? null);
                $read = $this->files->keepUnseen($read, $stored?->fields[$field->key] ?? null);
                $read = $this->stayHidden($read, $stored?->fields[$field->key] ?? null);
            }

            if ($wrong === []) {
                $given[$field->key] = $read;
            }

            foreach ($wrong as [$place, $message]) {
                $errors[] = self::error([$field->key, ...$place], $message);
            }
        }

        $wrongKeys = array_diff(array_map(strval(...), array_keys($sent)), array_keys($given));
        $view->prepare(array_values(array_filter($model->fields->where('type', 'relation')->map(fn (SchemaField $field) => RelationType::target($field->settings)['model'])->all())));
        $hidden = $this->hiddenLinks($view, $model);

        if ($stored === null) {
            foreach ($model->fields->whereIn('key', $hidden)->where('required', true) as $field) {
                $errors[] = self::error([$field->key], "{$field->label} is required, and this key may not see the entries it links to. It needs the permission \"see_published\" there.");
                $wrongKeys[] = $field->key;
                unset($given[$field->key]);
            }
        }

        if ($stored === null) {
            $given = AddressFill::fill($model, $given);
        }

        // A new entry is checked whole, so an empty required field is found. A
        // change is only checked where it changes something.
        $asked = array_diff($stored === null ? $model->fields->pluck('key')->all() : array_keys($given), $wrongKeys);
        $errors = [...$errors, ...$this->broken($model, $given, array_values($asked), $stored->fields ?? [])];

        $new = $this->entries->normalizeFields($model, Arr::except($given, array_map(fn (array $error) => $error['field'], $errors)));

        foreach ($model->fields->where('type', 'blocks') as $field) {
            if (array_key_exists($field->key, $new)) {
                $new[$field->key] = $this->blocks->carry($new[$field->key], $stored?->fields[$field->key] ?? null);
            }
        }
        $fields = [...$kept, ...$new];

        // Put back into what is saved and not into $new, so the place a
        // message gives for a block is the place it was sent at.
        if (! $view->caller->seesDrafts($model->id)) {
            foreach ($model->fields->where('type', 'blocks') as $field) {
                if (! array_key_exists($field->key, $new)) {
                    continue;
                }

                $fields[$field->key] = $this->withHidden($new[$field->key], $kept[$field->key] ?? null);
                $count = count($fields[$field->key] ?? []);
                $most = (int) ($field->settings['max'] ?? BlocksRule::MOST_BLOCKS);

                // The rule counted only what was sent.
                if ($count > $most && $count > count($kept[$field->key] ?? [])) {
                    $errors[] = self::error([$field->key], "This page can hold at most {$most} ".($most === 1 ? 'block' : 'blocks').', hidden ones included.');
                }
            }
        }

        if (! $proposal) {
            $this->mayPublish($model, $fields, $stored, $by);
        }

        foreach ($hidden as $key) {
            if (array_key_exists($key, $new) && RelationType::ids($new[$key]) !== RelationType::ids($kept[$key] ?? null)) {
                throw Refusal::permission('see_published', "This key may not see the entries \"{$key}\" links to, so it can't change that link.", Refusal::at('body', 'fields', $key));
            }
        }

        $errors = [...$errors, ...$this->badLinks($view, $model, $new, $kept)];

        foreach ($this->files->check($model, $new, $stored) as $place => $message) {
            $errors[] = self::error(explode('.', substr($place, 7)), $message);
        }

        if ($errors === [] && ! $proposal) {
            foreach ($this->checks->problems($model, $fields, $stored, $by) as $key => $messages) {
                foreach ($messages as $message) {
                    $errors[] = self::error($key === '' ? [] : [$key], $message);
                }
            }
        }

        if ($errors !== []) {
            throw Refusal::validation(array_map(fn (array $error) => ['pointer' => $error['pointer'], 'message' => $error['message']], $errors));
        }

        return $fields;
    }

    /**
     * An app that doesn't know the key sends a hidden block back without it,
     * which must not put the block online. False shows it.
     *
     * @param  array<array-key, mixed>  $sent
     * @return array<array-key, mixed>
     */
    private function stayHidden(array $sent, mixed $stored): array
    {
        $hidden = array_column(array_filter(BlockList::read($stored), fn (array $block) => isset($block['hidden'])), 'id', 'id');

        return array_map(
            fn (mixed $block) => is_array($block) && is_string($block['id'] ?? null) && isset($hidden[$block['id']]) && ! array_key_exists('hidden', $block)
                ? [...$block, 'hidden' => true]
                : $block,
            $sent,
        );
    }

    /**
     * The list a caller sent, with the hidden blocks it couldn't see, each
     * after the block it followed. One whose block is gone comes first, and
     * several of those keep their order.
     *
     * @param  list<array<string, mixed>>|null  $blocks  Normalized.
     * @param  list<array<string, mixed>>|null  $stored  Normalized.
     * @return list<array<string, mixed>>|null
     */
    private function withHidden(?array $blocks, ?array $stored): ?array
    {
        $blocks ??= [];
        $before = null;
        $front = 0;

        foreach ($stored ?? [] as $block) {
            $ids = array_column($blocks, 'id');

            if (isset($block['hidden']) && ! in_array($block['id'], $ids, true)) {
                $at = array_search($before, $ids, true);
                $to = $at === false ? $front : $at + 1;
                $front += $to <= $front ? 1 : 0;
                array_splice($blocks, $to, 0, [$block]);
            }

            $before = $block['id'];
        }

        return $blocks === [] ? null : $blocks;
    }

    /**
     * Refused before the values are told apart, since a caller that may not
     * change the entry at all has no use for what is wrong with them.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refusal
     */
    public function mayPublish(SchemaModel $model, array $fields, ?Entry $stored, User $by): void
    {
        $refusal = $this->publishing->refusal($model, $fields, $stored, $by);

        if ($refusal === null) {
            return;
        }

        $box = $refusal === PublishRefusal::Box ? $this->publishing->lockedKey($model, $by) : null;

        throw Refusal::permission('publish', match ($refusal) {
            PublishRefusal::Box => "This key may not publish, so \"{$box}\" has to stay as it is.",
            PublishRefusal::NewEntry => 'Everything in this model is public at once, and this key may not publish. Ask someone who may.',
            PublishRefusal::PublishedEntry => 'This entry is published, and this key may not publish. Ask someone who may.',
            PublishRefusal::Restore => 'Everything in this model is public, so a restored entry is too, and this key may not publish. Ask someone who may.',
        }, match ($refusal) {
            PublishRefusal::Box => Refusal::at('body', 'fields', (string) $box),
            PublishRefusal::NewEntry => '/path/model',
            default => '/path/id',
        });
    }

    /**
     * @param  array<string, mixed>  $given
     * @param  list<string>  $keys  The fields to check.
     * @param  array<array-key, mixed>  $held  What the entry holds already.
     * @return list<array{field: string, pointer: string, message: string}>
     */
    private function broken(SchemaModel $model, array $given, array $keys, array $held): array
    {
        $rules = array_filter($this->entries->rulesFor($model, $held), fn (string $path) => in_array(explode('.', $path)[0], $keys, true), ARRAY_FILTER_USE_KEY);
        $labels = $model->fields->pluck('label', 'key')->all();

        // An item of a list is called by the name of its field.
        $names = array_map(fn (string $path) => (string) $labels[explode('.', $path)[0]], array_combine(array_keys($rules), array_keys($rules)));
        $errors = [];

        foreach (Validator::make($given, $rules, self::MESSAGES, $names)->errors()->messages() as $path => $messages) {
            $errors[] = self::error(explode('.', $path), $messages[0]);
        }

        return $errors;
    }

    /**
     * The links to a model none of whose entries this caller may see.
     *
     * @return list<string>
     */
    private function hiddenLinks(CallerView $view, SchemaModel $model): array
    {
        return array_values($model->fields->where('type', 'relation')->filter(function (SchemaField $field) use ($view) {
            $id = RelationType::target($field->settings)['model'];

            return $id === null || (! $view->caller->sees($id) && ! $view->caller->seesDrafts($id));
        })->pluck('key')->all());
    }

    /**
     * A link to an entry the caller can't see gets the same answer as one to
     * nothing. A link the entry already holds isn't asked about, so one to
     * something since deleted doesn't stop other changes.
     *
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $kept
     * @return list<array{field: string, pointer: string, message: string}>
     */
    private function badLinks(CallerView $view, SchemaModel $model, array $new, array $kept): array
    {
        $fresh = [];
        $wanted = [];

        foreach ($model->fields->where('type', 'relation')->whereIn('key', array_keys($new)) as $field) {
            $ids = array_values(array_diff(RelationType::ids($new[$field->key]), RelationType::ids($kept[$field->key] ?? null)));
            $target = RelationType::target($field->settings)['model'];

            if ($ids !== []) {
                $fresh[] = [$field, $target, $ids];
                $wanted[(int) $target] = array_values(array_unique([...($wanted[(int) $target] ?? []), ...$ids]));
            }
        }

        $found = [];

        foreach ($wanted as $modelId => $ids) {
            $target = $view->modelById($modelId);
            $found[$modelId] = $target === null ? [] : array_filter(
                $this->entries->getMany($target, $ids),
                fn (Entry $entry) => ! $this->entries->isTrashed($entry) && $view->sees($target, $entry),
            );
        }

        $errors = [];

        foreach ($fresh as [$field, $target, $ids]) {
            $missing = array_values(array_filter($ids, fn (int $id) => ! isset($found[(int) $target][$id])));

            if ($missing !== []) {
                $errors[] = self::error([$field->key], "Entry {$missing[0]} can't be linked. Pick another or clear it.");
            }
        }

        return $errors;
    }

    /**
     * @param  list<string|int>  $place  Under /body/fields.
     * @return array{field: string, pointer: string, message: string}
     */
    private static function error(array $place, string $message): array
    {
        return ['field' => (string) ($place[0] ?? ''), 'pointer' => Refusal::at('body', 'fields', ...$place), 'message' => $message];
    }
}
