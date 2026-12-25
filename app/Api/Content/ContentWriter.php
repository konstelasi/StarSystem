<?php

namespace App\Api\Content;

use App\Access\Ability;
use App\Api\ApiCaller;
use App\Api\Refusal;
use App\Entries\CheckedWrites;
use App\Entries\EntryChangedException;
use App\Entries\EntryChecks;
use App\Entries\EntryManager;
use App\Entries\EntryProposals;
use App\Entries\EntryRestorer;
use App\Entries\RestoredEntry;
use App\Models\EntryProposal;
use App\Models\SchemaModel;
use App\Models\User;
use App\Schema\SchemaManager;
use Closure;
use Illuminate\Support\Arr;
use StarDust\Exception\EntryNotFoundException;
use StarDust\Exception\ModelDeletionInProgressException;
use StarDust\Exception\UncoercibleSlotValueException;
use StarDust\Read\Entry;

/**
 * Creates and changes entries for an API key, in the forms and by the rules
 * the content API promises. The HTTP addresses and the tools for AI apps both
 * call it, so a permission is checked once and in one place.
 *
 * Every call can end in a Refusal. Values are given by field name in the form
 * an app sends them.
 */
final class ContentWriter
{
    /** How often a change that names no version is tried again when somebody else saves first. */
    private const TRIES = 5;

    public function __construct(
        private readonly EntryManager $entries,
        private readonly EntryForms $forms,
        private readonly EntryInput $input,
        private readonly EntryChecks $checks,
        private readonly CheckedWrites $writes,
        private readonly EntryRestorer $restorer,
        private readonly EntryProposals $proposals,
        private readonly SchemaManager $schema,
    ) {}

    /**
     * Refuses a caller that can't do this to any entry of the model, before
     * anything it sent is looked at.
     *
     * @param  string  $ability  One of Ability::ENTRIES_CREATE, _UPDATE, _TRASH, _RESTORE and _DELETE.
     */
    public function expect(ApiCaller $caller, string $name, string $ability): void
    {
        $this->open($caller, $name, $ability);
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array{data: array<string, mixed>}
     */
    public function create(ApiCaller $caller, string $name, array $fields): array
    {
        [$view, $model, $by] = $this->open($caller, $name, Ability::ENTRIES_CREATE);
        $id = $this->writes->run($model, function () use ($caller, $view, $model, $by, $fields) {
            $this->inStep($model);
            $values = $this->input->read($view, $model, $fields, null, $by);

            return $this->saved(fn () => $this->entries->create($model, $values, $by->id, $caller->key?->id));
        });

        return $this->answer($view, $model, $id);
    }

    /**
     * Changes the fields that are given and leaves the others.
     *
     * @param  array<array-key, mixed>  $fields
     * @param  int|null  $version  The version the change was made from, or null to save whatever happened since.
     * @return array{data: array<string, mixed>}
     */
    public function update(ApiCaller $caller, string $name, int $id, array $fields, ?int $version = null): array
    {
        [$view, $model, $by] = $this->open($caller, $name, Ability::ENTRIES_UPDATE);
        $this->writes->run($model, fn () => $this->change($caller, $view, $model, $by, $id, $fields, $version));

        return $this->answer($view, $model, $id);
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    private function change(ApiCaller $caller, CallerView $view, SchemaModel $model, User $by, int $id, array $fields, ?int $version): void
    {
        $this->inStep($model);

        for ($try = 1; $try <= self::TRIES; $try++) {
            $entry = $this->entry($view, $model, $id, Ability::ENTRIES_UPDATE);

            if ($this->entries->isTrashed($entry)) {
                throw Refusal::entryInTrash();
            }

            $stored = $this->entries->version($entry);

            if ($version !== null && $version !== $stored) {
                throw $this->conflict($view, $model, $entry);
            }

            $values = $this->input->read($view, $model, $fields, $entry, $by);

            try {
                // Based on what was just read even when the app named no
                // version, since the checks and the fields it left out come
                // from there.
                $this->saved(fn () => $this->entries->update($model, $id, $values, $by->id, $stored, $caller->key?->id));

                return;
            } catch (EntryChangedException $e) {
                if ($version !== null) {
                    throw $this->conflict($view, $model, $e->entry);
                }
            }
        }

        throw Refusal::unavailable(1, 'This entry is being changed by others right now. Try again shortly.');
    }

    /**
     * Keeps a change for a person to accept, with the permission to edit and
     * without the one to publish. Nothing of the entry changes here.
     *
     * @param  array<array-key, mixed>  $fields
     * @param  int  $version  The version the change was made from.
     */
    public function propose(ApiCaller $caller, string $name, int $id, array $fields, int $version, ?string $reason): EntryProposal
    {
        [$view, $model, $by] = $this->open($caller, $name, Ability::ENTRIES_UPDATE);
        $this->inStep($model);
        $entry = $this->entry($view, $model, $id, Ability::ENTRIES_UPDATE);
        $key = $caller->key ?? throw Refusal::keyRequired();

        if ($this->entries->isTrashed($entry)) {
            throw Refusal::entryInTrash();
        }

        if ($version !== $this->entries->version($entry)) {
            throw $this->conflict($view, $model, $entry);
        }

        $values = $this->input->read($view, $model, $fields, $entry, $by, proposal: true);

        if ($this->proposals->full($key->id, $id)) {
            throw new Refusal('rate_limited', 429, EntryProposals::MOST_WAITING.' suggestions of this connection are waiting for a person. Ask them to look at those first.');
        }

        return $this->proposals->keep($model, $entry, $key->id, Arr::only($values, array_map(strval(...), array_keys($fields))), $reason)
            ?? throw Refusal::malformed('The entry already holds these values.', '/arguments');
    }

    /**
     * Saves and restores read the entry by the field names StarSystem knows,
     * so they wait while StarDust already has another name for one of them.
     */
    private function inStep(SchemaModel $model): void
    {
        if ($this->schema->outOfStep($model)) {
            throw Refusal::unavailable(60, "The last change to this model didn't finish, so entries can't be saved or restored yet. Somebody has to open the model builder and finish it.");
        }
    }

    /**
     * @param  int|null  $version  The version the caller last read, or null to trash whatever happened since.
     * @return array{data: array<string, mixed>}
     */
    public function trash(ApiCaller $caller, string $name, int $id, ?int $version = null): array
    {
        [$view, $model, $by] = $this->open($caller, $name, Ability::ENTRIES_TRASH);
        $entry = $this->entry($view, $model, $id, Ability::ENTRIES_TRASH);

        if (! $this->entries->isTrashed($entry)) {
            if ($version !== null && $version !== $this->entries->version($entry)) {
                throw $this->conflict($view, $model, $entry);
            }

            // Compared again under the entry's lock, where no save can slip in.
            try {
                $this->saved(fn () => $this->entries->trash($model, $entry, $by->id, $version));
            } catch (EntryChangedException $e) {
                throw $this->conflict($view, $model, $e->entry);
            }
        }

        return $this->answer($view, $model, $id);
    }

    /**
     * An entry that would be public again comes back as a draft when the
     * caller may not publish, and a value its field no longer takes is left
     * out. `notice` says so.
     *
     * @return array{data: array<string, mixed>, notice?: string}
     */
    public function restore(ApiCaller $caller, string $name, int $id): array
    {
        [$view, $model, $by] = $this->open($caller, $name, Ability::ENTRIES_RESTORE);
        try {
            // Read under the lock, since who may bring it back published is
            // decided from what it holds.
            $restored = $this->writes->run($model, function () use ($caller, $view, $model, $by, $id) {
                $entry = $this->entry($view, $model, $id, Ability::ENTRIES_RESTORE);

                if (! $this->entries->isTrashed($entry)) {
                    return new RestoredEntry(false, []);
                }

                $this->inStep($model);

                return $this->takeBack($caller, $model, $entry, $by);
            });
        } catch (EntryChangedException) {
            throw Refusal::unavailable(1, 'This entry is being changed by others right now. Try again shortly.');
        }

        $notices = array_filter([
            $restored->asDraft ? 'Restored as unpublished, because this key may not publish.' : null,
            $restored->left !== [] ? 'Left empty, because the old value no longer fits: '.implode(', ', array_keys($restored->left)).'.' : null,
        ]);

        return [
            ...$this->answer($view, $model, $id),
            ...($notices === [] ? [] : ['notice' => implode(' ', $notices)]),
        ];
    }

    private function takeBack(ApiCaller $caller, SchemaModel $model, Entry $entry, User $by): RestoredEntry
    {
        $fields = $this->entries->withSetAside($model, $entry->fields);
        $this->input->mayPublish($model, $fields, $entry, $by);
        $errors = [];

        // Something may have changed while it was away, such as its address
        // being given to another entry.
        foreach ($this->checks->problems($model, $fields, $entry, $by) as $messages) {
            foreach ($messages as $message) {
                $errors[] = ['pointer' => '/path/id', 'message' => $message];
            }
        }

        if ($errors !== []) {
            throw Refusal::validation($errors);
        }

        return $this->saved(fn () => $this->restorer->restore($model, $entry, $by, $caller->key?->id));
    }

    /**
     * Deletes a trashed entry for good.
     */
    public function delete(ApiCaller $caller, string $name, int $id): void
    {
        [$view, $model, $by] = $this->open($caller, $name, Ability::ENTRIES_DELETE);
        $entry = $this->entry($view, $model, $id, Ability::ENTRIES_DELETE);

        if (! $this->entries->isTrashed($entry)) {
            throw Refusal::entryNotInTrash();
        }

        // Somebody may have restored it since it was read above.
        if (! $this->saved(fn () => $this->entries->delete($model, $entry, $by->id))) {
            throw Refusal::entryNotInTrash();
        }
    }

    /**
     * @return array{CallerView, SchemaModel, User}
     */
    private function open(ApiCaller $caller, string $name, string $ability): array
    {
        $view = CallerView::of($caller);
        $model = $view->model($name);
        $by = $caller->account();

        if ($by === null || ! $caller->may($ability, $model->id)) {
            throw ContentReader::lacks($caller, $ability, $model);
        }

        return [$view, $model, $by];
    }

    /**
     * The entry, when the caller may do this to it. One it may not see looks
     * as if it didn't exist, unless it may act on it all the same.
     */
    private function entry(CallerView $view, SchemaModel $model, int $id, string $ability): Entry
    {
        $entry = $this->entries->get($model, $id);

        if ($entry !== null && $view->caller->mayOnEntry($ability, $this->entries->createdBy($entry), $model->id)) {
            return $entry;
        }

        throw $entry === null || ! $view->sees($model, $entry)
            ? Refusal::entryNotFound()
            : Refusal::permission(ModelForms::PERMISSIONS[$ability], 'This key may only do this to entries it created.', '/path/id');
    }

    private function conflict(CallerView $view, SchemaModel $model, Entry $entry): Refusal
    {
        return Refusal::versionConflict($view->sees($model, $entry) ? $this->entries->version($entry) : null);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $save
     * @return T
     */
    private function saved(Closure $save): mixed
    {
        try {
            return $save();
        } catch (EntryNotFoundException) {
            throw Refusal::entryNotFound();
        } catch (ModelDeletionInProgressException) {
            throw Refusal::modelNotFound();
        } catch (UncoercibleSlotValueException) {
            // Such as a number with more digits than the database keeps.
            throw Refusal::validation([['pointer' => '/body/fields', 'message' => 'One of these values is too large to be stored.']]);
        }
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    private function answer(CallerView $view, SchemaModel $model, int $id): array
    {
        $entry = $this->entries->get($model, $id) ?? throw Refusal::entryNotFound();

        return ['data' => $this->forms->present($view, $model, [$entry])[0]];
    }
}
