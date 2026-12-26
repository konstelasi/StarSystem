<?php

namespace App\PublicAccess;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Models\EntryVersion;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\User;
use StarDust\Read\Entry;

/**
 * What an account that may not publish can't do to the entries of a public
 * model. It can't tick or untick the published box, change an entry that is
 * published, or put one back online from the trash. Where the model has no
 * box everything in it is public, so it can't create, change or restore there.
 *
 * EntryChecks asks this for every save, so the admin and the API follow one
 * rule. An API key is asked about through the account it acts as. On a private
 * model nothing is published and there is nothing to refuse.
 */
final class PublishRule
{
    public function __construct(
        private readonly PublicAccess $public,
        private readonly SiteAccess $access,
        private readonly EntryManager $entries,
    ) {}

    /**
     * Why this save is refused, or null when publishing has nothing against it.
     *
     * @param  array<string, mixed>  $fields  The values to be saved, all of them, keyed by field key.
     * @param  Entry|null  $stored  The entry being saved, or null for a new one.
     * @param  User|null  $by  Null for an account that is gone, which may publish nothing.
     */
    public function refusal(SchemaModel $model, array $fields, ?Entry $stored, ?User $by): ?PublishRefusal
    {
        $public = $this->heldBackOn($model, $by);

        if ($public === null) {
            return null;
        }

        $trashed = $stored !== null && $this->entries->isTrashed($stored);

        if ($public->publishedField === null) {
            return match (true) {
                $stored === null => PublishRefusal::NewEntry,
                $trashed => PublishRefusal::Restore,
                default => PublishRefusal::PublishedEntry,
            };
        }

        $box = $this->box($model, $public);

        if ($box === null) {
            return null;
        }

        $published = $this->ticked($stored->fields ?? [], $box->key);

        if ($published && ! $trashed) {
            return PublishRefusal::PublishedEntry;
        }

        return $this->ticked($fields, $box->key) === $published ? null : PublishRefusal::Box;
    }

    /**
     * The same as a message, under the key of the field it belongs to, which
     * is empty when no field is to blame, as EntryChecks answers.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, list<string>>
     */
    public function problems(SchemaModel $model, array $fields, ?Entry $stored, ?User $by): array
    {
        $refusal = $this->refusal($model, $fields, $stored, $by);

        if ($refusal === null) {
            return [];
        }

        $box = $refusal === PublishRefusal::Box ? $this->lockedBox($model, $by) : null;

        return [$box->key ?? '' => [match ($refusal) {
            PublishRefusal::Box => "You may not publish or unpublish entries of {$model->label}, so \"{$box?->label}\" has to stay as it is.",
            PublishRefusal::NewEntry => "Everything in {$model->label} is public as soon as it is saved, and you may not publish entries of this model.",
            PublishRefusal::PublishedEntry => "This entry is published, so a change to it is public at once, and you may not publish entries of {$model->label}. Ask someone who may.",
            PublishRefusal::Restore => "Everything in {$model->label} is public, and you may not publish entries of this model. Ask someone who may.",
        }]];
    }

    /**
     * The key of the box that publishes an entry of this model, or null on a
     * model that has none to tick.
     */
    public function boxKey(SchemaModel $model): ?string
    {
        $public = $this->public->forModel($model);

        return $public === null ? null : $this->box($model, $public)?->key;
    }

    /**
     * The key of the published box when this account may not change it, for a
     * form to show it switched off. Null when it may, or there is none.
     */
    public function lockedKey(SchemaModel $model, ?User $by): ?string
    {
        return $this->lockedBox($model, $by)?->key;
    }

    /**
     * The key of the box to untick while this entry leaves the trash, because
     * it would be public again and this account may not publish. EntryRestorer
     * does it.
     */
    public function keyToUntick(SchemaModel $model, Entry $trashed, User $by): ?string
    {
        $key = $this->lockedKey($model, $by);

        return $key !== null && $this->ticked($this->entries->withSetAside($model, $trashed->fields), $key) ? $key : null;
    }

    /**
     * Whether this account's hold on the model's entries is enough to make
     * them public, or to change which box publishes them. One click there can
     * put every entry online, so it takes seeing and publishing them.
     */
    public function mayOpen(User $by, int $modelId): bool
    {
        return $this->access->allows($by, Ability::ENTRIES_VIEW, $modelId)
            && $this->access->allows($by, Ability::ENTRIES_PUBLISH, $modelId);
    }

    /**
     * Whether anyone can read this entry now.
     */
    public function isPublished(SchemaModel $model, Entry $entry): bool
    {
        $public = $this->public->forModel($model);

        if ($public === null || $this->entries->isTrashed($entry)) {
            return false;
        }

        $box = $this->box($model, $public);

        return $public->publishedField === null || ($box !== null && $this->ticked($entry->fields, $box->key));
    }

    /**
     * Whether anyone could read the entry while it was at this version.
     */
    public function wasPublished(SchemaModel $model, EntryVersion $version): bool
    {
        $public = $this->public->forModel($model);
        $box = $public === null ? null : $this->box($model, $public);

        return $public !== null && ($public->publishedField === null
            || ($box !== null && (int) ($version->held($box)['value'] ?? 0) === 1));
    }

    /**
     * How the admin words an entry's state, or null on a model that isn't
     * public or has no published box, where there are no drafts to tell apart.
     *
     * @return 'draft'|'published'|null
     */
    public function state(SchemaModel $model, Entry $entry): ?string
    {
        return $this->states($model, [$entry])[$entry->id];
    }

    /**
     * The state of each of a model's entries, asking once how the model is
     * public, so that a list costs no more than one entry.
     *
     * @param  list<Entry>  $entries
     * @return array<int, 'draft'|'published'|null> By entry id.
     */
    public function states(SchemaModel $model, array $entries): array
    {
        $public = $this->public->forModel($model);
        $box = $public === null ? null : $this->box($model, $public);
        $states = [];

        foreach ($entries as $entry) {
            $states[$entry->id] = $box === null ? null : ($this->ticked($entry->fields, $box->key) ? 'published' : 'draft');
        }

        return $states;
    }

    /**
     * How the model is public, if it is and this account may not publish on it.
     */
    private function heldBackOn(SchemaModel $model, ?User $by): ?PublicModel
    {
        return $by !== null && $this->access->allows($by, Ability::ENTRIES_PUBLISH, $model->id) ? null : $this->public->forModel($model);
    }

    private function lockedBox(SchemaModel $model, ?User $by): ?SchemaField
    {
        $public = $this->heldBackOn($model, $by);

        return $public === null ? null : $this->box($model, $public);
    }

    private function box(SchemaModel $model, PublicModel $public): ?SchemaField
    {
        /** @var SchemaField|null */
        return $public->publishedField === null ? null : $model->fields->firstWhere('id', $public->publishedField);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function ticked(array $fields, string $key): bool
    {
        return (int) ($fields[$key] ?? 0) === 1;
    }
}
