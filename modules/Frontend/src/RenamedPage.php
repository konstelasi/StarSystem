<?php

namespace Modules\Frontend;

use App\Entries\EntryChange;
use App\Entries\EntryManager;
use App\Entries\EntryVersions;
use App\Entries\EntryWritten;
use App\Models\SchemaField;

/**
 * Says where a page at the root address has gone, when the Website page names
 * it by its address and that address changes, so the setting can follow it.
 */
final class RenamedPage
{
    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly AddressLookup $addresses,
        private readonly EntryManager $entries,
        private readonly EntryVersions $versions,
    ) {}

    /**
     * The new address of the page that had $address just before this write and
     * has it no longer, or null. A draft counts too, since a page is often
     * renamed before it is published.
     */
    public function from(EntryWritten $event, string $address): ?string
    {
        // A page taken out of the trash can come back under another address.
        if (! in_array($event->change, [EntryChange::Updated, EntryChange::Restored], true)) {
            return null;
        }

        $route = null;

        foreach ($this->settings->rows() as $row) {
            if ($row->modelId === $event->model->id && $row->isRoot()) {
                $route = $row;
            }
        }

        /** @var SchemaField|null $field */
        $field = $route === null ? null : $event->model->fields->firstWhere('id', $route->slugField);
        $entry = $field === null ? null : $this->entries->get($event->model, $event->entryId);

        if ($route === null || $field === null || $entry === null) {
            return null;
        }

        $new = $entry->fields[$field->key] ?? null;

        if (! is_string($new) || $new === $address || preg_match(FrontendSettings::ADDRESS_PATTERN, $new) !== 1) {
            return null;
        }

        $before = $this->versions->find($event->model, $entry->id, $this->entries->version($entry) - 1);

        // Another page can have taken the address while this one was in the trash, and is the one named now.
        if ($before === null || $before->held($field)['value'] !== $address || $this->addresses->taken($event->model, $route, $address, $entry->id)) {
            return null;
        }

        return $new;
    }
}
