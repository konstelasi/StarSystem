<?php

namespace App\Entries;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Models\EntryProposal;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublishRule;
use App\Schema\FieldTypes\FieldTypeRegistry;
use App\Schema\SchemaManager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Validator;
use StarDust\Read\Entry;

/**
 * Changes to entries that wait for a person, on the current site.
 *
 * A proposal holds only the fields it would change. Accepting one is the
 * person's own save, so it goes through every check their form would, and
 * only while those fields still hold what they held when it was suggested.
 */
final class EntryProposals
{
    /** Most proposals one key may have waiting on a site. */
    public const MOST_WAITING = 50;

    private const DECIDED_DAYS = 30;

    private const WAITING_DAYS = 90;

    /** How many the dashboard names. */
    private const LISTED = 10;

    /** How many it reads at a time to find them, and how often at most. */
    private const READ = 100;

    private const READS = 5;

    public function __construct(
        private readonly EntryManager $entries,
        private readonly EntryLinks $links,
        private readonly EntryFiles $files,
        private readonly EntryChecks $checks,
        private readonly CheckedWrites $writes,
        private readonly PublishRule $publishing,
        private readonly SiteAccess $access,
        private readonly SchemaManager $schema,
        private readonly FieldTypeRegistry $types,
    ) {}

    /**
     * Whether a key has no room for one more. The one it has waiting for this
     * entry doesn't count, since a new one takes its place.
     */
    public function full(int $keyId, int $entryId): bool
    {
        return EntryProposal::query()
            ->where('status', EntryProposal::WAITING)
            ->where('key_id', $keyId)
            ->where('entry_id', '!=', $entryId)
            ->count() >= self::MOST_WAITING;
    }

    /**
     * Keeps a change a key suggests, in place of the one it had waiting for
     * this entry.
     *
     * @param  array<string, mixed>  $values  The new values by field key, in the stored form.
     * @return EntryProposal|null Null when the entry holds these values already.
     */
    public function keep(SchemaModel $model, Entry $entry, int $keyId, array $values, ?string $reason): ?EntryProposal
    {
        $now = $this->now($model, $entry);
        $changed = $this->entries->changedKeys($model, array_intersect_key($now, $values), $values);
        $changes = [];

        foreach ($model->fields->whereIn('key', $changed) as $field) {
            $changes[$field->id] = ['label' => $field->label, 'before' => $now[$field->key] ?? null, 'after' => $values[$field->key]];
        }

        if ($changes === []) {
            return null;
        }

        // A new row and not a changed one, so a person who has the old one in
        // front of them can't accept values they never saw.
        EntryProposal::query()
            ->where('status', EntryProposal::WAITING)
            ->where('key_id', $keyId)
            ->where('entry_id', $entry->id)
            ->delete();

        return EntryProposal::create([
            'model_id' => $model->id,
            'entry_id' => $entry->id,
            'key_id' => $keyId,
            'changes' => $changes,
            'reason' => $reason,
            'status' => EntryProposal::WAITING,
        ]);
    }

    /**
     * What waits for an entry, oldest first, as this account is to see it.
     * `before` and `after` are values by field key. `stale` names the fields
     * that changed since, and `blocked` says why this account can't accept.
     *
     * @return list<array{id: int, key: string, reason: string|null, created_at: string, before: array<string, mixed>, after: array<string, mixed>, stale: list<string>, blocked: string|null}>
     */
    public function forPage(SchemaModel $model, Entry $entry, User $user): array
    {
        $waiting = EntryProposal::query()
            ->with('apiKey:id,name')
            ->where('status', EntryProposal::WAITING)
            ->where('model_id', $model->id)
            ->where('entry_id', $entry->id)
            ->orderBy('id')
            ->get();

        if ($waiting->isEmpty()) {
            return [];
        }

        $hidden = $this->links->hiddenKeys($model, $user);

        return array_values($waiting->map(function (EntryProposal $proposal) use ($model, $entry, $user, $hidden) {
            $before = [];
            $after = [];

            foreach ($proposal->changes as $id => $change) {
                $field = $model->fields->firstWhere('id', $id);

                if ($field !== null && ! in_array($field->key, $hidden, true)) {
                    $before[$field->key] = $change['before'];
                    $after[$field->key] = $change['after'];
                }
            }

            return [
                'id' => $proposal->id,
                'key' => $proposal->apiKey->name,
                'reason' => $proposal->reason,
                'created_at' => $proposal->created_at->format(DATE_ATOM),
                'before' => $before,
                'after' => $after,
                'stale' => $this->stale($model, $entry, $proposal),
                'blocked' => $this->blocked($model, $entry, $proposal, $user),
            ];
        })->all());
    }

    /**
     * Saves a proposal as this person's own change.
     *
     * @return string|null Why nothing was saved, or null when it was.
     */
    public function accept(SchemaModel $model, int $entryId, EntryProposal $proposal, User $user): ?string
    {
        try {
            return $this->writes->run($model, function () use ($model, $entryId, $proposal, $user) {
                // The fields are read by the names StarSystem knows, and
                // StarDust may already have another name for one of them.
                if ($this->schema->outOfStep($model)) {
                    return "The last change to this model didn't finish, so nothing was saved. Open the model builder and finish it, then try again.";
                }

                $entry = $this->entries->get($model, $entryId);

                if ($entry === null || $this->entries->isTrashed($entry)) {
                    return 'This entry is in the trash, so restore it first.';
                }

                // Somebody may have decided on it since the page was opened.
                if (! EntryProposal::query()->whereKey($proposal->id)->where('status', EntryProposal::WAITING)->exists()) {
                    return 'This suggestion is no longer waiting.';
                }

                $stale = $this->stale($model, $entry, $proposal);

                if ($stale !== []) {
                    return implode(', ', $stale).(count($stale) === 1 ? ' was' : ' were').' changed after this was suggested, so it no longer fits.';
                }

                $blocked = $this->blocked($model, $entry, $proposal, $user);

                if ($blocked !== null) {
                    return $blocked;
                }

                $after = [];

                foreach ($proposal->changes as $id => $change) {
                    $after[$model->fields->firstWhere('id', $id)->key ?? $id] = $change['after'];
                }

                $fields = [...$this->now($model, $entry), ...$after];
                $problem = $this->problem($model, $entry, $fields, $after, $user);

                if ($problem !== null) {
                    return $problem;
                }

                $this->entries->update($model, $entryId, $fields, $user->id, $this->entries->version($entry));
                $this->decide($proposal, EntryProposal::ACCEPTED, $user);

                return null;
            });
        } catch (LockTimeoutException) {
            return 'Someone else is saving this entry. Try again in a moment.';
        } catch (EntryChangedException) {
            return 'Somebody saved this entry in the meantime, so nothing was saved. Look at the suggestion again.';
        }
    }

    public function dismiss(EntryProposal $proposal, User $user): void
    {
        $this->decide($proposal, EntryProposal::DISMISSED, $user);
    }

    /**
     * The oldest proposals this account may decide on, for its dashboard.
     *
     * @return list<array{id: int, key: string, model: string, title: string, url: string}>
     */
    public function waitingFor(User $user): array
    {
        $waiting = EntryProposal::query()->where('status', EntryProposal::WAITING);
        $models = SchemaModel::query()->with('fields')
            ->whereIn('id', (clone $waiting)->distinct()->pluck('model_id'))
            ->get()
            ->filter(fn (SchemaModel $model) => ! $model->isDeleting()
                && $this->access->allows($user, Ability::ENTRIES_VIEW, $model->id)
                && $this->access->allows($user, Ability::ENTRIES_UPDATE, $model->id))
            ->keyBy('id');

        if ($models->isEmpty()) {
            return [];
        }

        // Some are for entries of other authors or in the trash, so more are
        // read than are shown. Not all of them, so the dashboard stays quick.
        $list = [];
        $after = 0;

        for ($read = 1; $read <= self::READS; $read++) {
            $rows = (clone $waiting)->with('apiKey:id,name')->whereIn('model_id', $models->keys())->where('id', '>', $after)->orderBy('id')->limit(self::READ)->get();
            $entries = $rows->groupBy('model_id')->map(fn ($group, $modelId) => $this->entries->getMany($models[$modelId], array_values(array_unique($group->pluck('entry_id')->all()))));

            foreach ($rows as $proposal) {
                $model = $models[$proposal->model_id];
                $entry = $entries[$proposal->model_id][$proposal->entry_id] ?? null;

                if ($entry === null || $this->entries->isTrashed($entry)
                    || ! $this->access->mayOnEntry($user, Ability::ENTRIES_UPDATE, $this->entries->createdBy($entry), $model->id)) {
                    continue;
                }

                $named = $model->fields->first(fn (SchemaField $field) => $field->type === 'text' && trim((string) ($entry->fields[$field->key] ?? '')) !== '');
                $list[] = [
                    'id' => $proposal->id,
                    'key' => $proposal->apiKey->name,
                    'model' => $model->label,
                    'title' => EntryLinks::text($entry, $named?->key),
                    'url' => route('admin.models.entries.edit', ['model' => $model->id, 'entry' => $entry->id], false),
                ];

                if (count($list) === self::LISTED) {
                    return $list;
                }
            }

            if ($rows->count() < self::READ) {
                break;
            }

            $after = $rows->last()->id;
        }

        return $list;
    }

    /**
     * Removes decided proposals after a month and ones nobody decided on
     * after three, on every site.
     */
    public function prune(): int
    {
        $before = fn (int $days) => CarbonImmutable::now()->subDays($days);

        return EntryProposal::withoutGlobalScopes()
            ->where(fn ($query) => $query
                ->where(fn ($decided) => $decided->where('status', '!=', EntryProposal::WAITING)->where('decided_at', '<', $before(self::DECIDED_DAYS)))
                ->orWhere(fn ($waiting) => $waiting->where('status', EntryProposal::WAITING)->where('created_at', '<', $before(self::WAITING_DAYS))))
            ->toBase()
            ->delete();
    }

    /**
     * @return array<string, mixed>
     */
    private function now(SchemaModel $model, Entry $entry): array
    {
        return $this->entries->normalizeFields($model, $entry->fields);
    }

    /**
     * The labels of the fields that no longer hold what the proposal started
     * from. A change to any other field doesn't matter.
     *
     * @return list<string>
     */
    private function stale(SchemaModel $model, Entry $entry, EntryProposal $proposal): array
    {
        $now = $this->now($model, $entry);
        $stale = [];

        foreach ($proposal->changes as $id => $change) {
            $field = $model->fields->firstWhere('id', $id);

            if ($field === null || $this->entries->changedKeys($model, [$field->key => $change['before']], [$field->key => $now[$field->key] ?? null]) !== []) {
                $stale[] = $field->label ?? $change['label'];
            }
        }

        return $stale;
    }

    /**
     * Why this account can't accept the proposal, whatever its values are.
     */
    private function blocked(SchemaModel $model, Entry $entry, EntryProposal $proposal, User $user): ?string
    {
        if (! $this->access->mayOnEntry($user, Ability::ENTRIES_UPDATE, $this->entries->createdBy($entry), $model->id)) {
            return "You can't accept this, because your role doesn't let you change this entry.";
        }

        $publishing = $this->publishing->problems($model, $entry->fields, $entry, $user);

        if ($publishing !== []) {
            return array_values($publishing)[0][0];
        }

        $hidden = $this->links->hiddenKeys($model, $user);

        foreach (array_keys($proposal->changes) as $id) {
            $field = $model->fields->firstWhere('id', $id);

            if ($field === null) {
                continue;
            }

            if (in_array($field->key, $hidden, true)) {
                return "This changes a link you can't see.";
            }

            // Nothing can check its value without the module.
            if (! $this->types->has($field->type)) {
                return "{$field->label} comes from a module that is switched off, so this can't be accepted now.";
            }
        }

        return null;
    }

    /**
     * What a save by this person would refuse, asked the way their form
     * would ask it.
     *
     * @param  array<string, mixed>  $fields  The whole entry as it would be saved.
     * @param  array<string, mixed>  $changed  The new values among them.
     */
    private function problem(SchemaModel $model, Entry $entry, array $fields, array $changed, User $user): ?string
    {
        $values = [];

        foreach ($model->fields->whereIn('key', array_keys($changed)) as $field) {
            $values[$field->key] = $this->entries->submitted($field, $changed[$field->key]);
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

        // These look at the entry as a whole, so they come last.
        $problems = [
            ...array_values($this->files->check($model, $fields, $entry)),
            ...array_values($this->links->check($model, $fields, $entry)),
            ...array_merge([], ...array_values($this->checks->problems($model, $fields, $entry, $user))),
        ];

        return $problems[0] ?? null;
    }

    private function decide(EntryProposal $proposal, string $status, User $user): void
    {
        $proposal->update(['status' => $status, 'decided_by' => $user->id, 'decided_at' => CarbonImmutable::now()]);
    }
}
