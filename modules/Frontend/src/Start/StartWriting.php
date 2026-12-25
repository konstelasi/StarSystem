<?php

namespace Modules\Frontend\Start;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryManager;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\Schema\SchemaManager;
use StarDust\Read\Entry;

/**
 * Whether a first draft of pages can be written into a starter site, and which
 * of the pages it made are still as it left them.
 */
final class StartWriting
{
    public function __construct(
        private readonly StarterSite $starter,
        private readonly SiteAccess $access,
        private readonly SchemaManager $schema,
        private readonly EntryManager $entries,
        private readonly PublicAccess $public,
    ) {}

    /**
     * The model of the starter's pages, or null when no draft can be written
     * into it: the starter isn't made or its box is closed, or someone changed
     * the model in a way that leaves no place for one.
     */
    public function model(): ?SchemaModel
    {
        $model = $this->starter->state() === 'done' ? $this->starter->pagesModel() : null;

        if ($model === null || $model->isDeleting() || $this->schema->outOfStep($model)) {
            return null;
        }

        $types = $model->fields->pluck('type', 'key');

        if ($types->get('body') !== 'blocks' || ! $types->has('title') || ! $types->has('address') || $types->get('published') !== 'checkbox') {
            return null;
        }

        // With every entry public, a draft would be online as soon as it is saved.
        $public = $this->public->forModel($model);

        return $public !== null && $public->publishedField === null ? null : $model;
    }

    /**
     * Whether the account could set up the starter site and add pages to it.
     */
    public function allows(User $user, SchemaModel $model): bool
    {
        return $this->starter->allows($user) && $this->access->allows($user, Ability::ENTRIES_CREATE, $model->id);
    }

    /**
     * The home, about or contact page the starter made, when nobody has saved
     * it since and this account may fill it in. The home page is online from
     * the start. The other two count only while they are drafts.
     */
    public function untouched(SchemaModel $model, string $name, User $user): ?Entry
    {
        $id = $this->starter->entryId($name);
        $entry = $id === null ? null : $this->entries->get($model, $id);

        if ($entry === null || $this->entries->isTrashed($entry) || $this->entries->version($entry) !== 1
            || ($name !== 'home' && (bool) ($entry->fields['published'] ?? false))) {
            return null;
        }

        return $this->access->mayOnEntry($user, Ability::ENTRIES_UPDATE, $this->entries->createdBy($entry), $model->id) ? $entry : null;
    }
}
