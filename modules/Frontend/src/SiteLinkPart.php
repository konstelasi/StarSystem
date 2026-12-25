<?php

namespace Modules\Frontend;

use App\Entries\EntryManager;
use App\Models\User;
use App\Slots\EntryFormSlot;
use App\Slots\Slot;
use App\Slots\SlotPart;

/**
 * Links from the form of a saved entry to its page: a preview of what is
 * saved, and the page on the site once visitors can see it. A model without
 * an address has neither, and so has an entry in the trash.
 */
final class SiteLinkPart implements SlotPart
{
    public function __construct(
        private readonly DraftPage $pages,
        private readonly EntryManager $entries,
    ) {}

    public function script(): string
    {
        return 'link.js';
    }

    public function component(): string
    {
        return 'SiteLink';
    }

    /**
     * @return array{url: string|null, preview_url: string, beside_url: string, version: int}|null
     */
    public function props(Slot $slot, User $user): ?array
    {
        if (! $slot instanceof EntryFormSlot || $slot->entryId === null) {
            return null;
        }

        $entry = $this->entries->get($slot->model, $slot->entryId);
        $match = $entry === null || $this->entries->isTrashed($entry) ? null : $this->pages->match($slot->model, $entry);

        if ($match === null) {
            return null;
        }

        $preview = ['model' => $slot->model->id, 'entry' => $slot->entryId];

        return [
            'url' => $this->pages->liveAddress($match),
            'preview_url' => route('frontend.preview', $preview),
            'beside_url' => route('frontend.preview', [...$preview, 'beside' => 1]),
            // The page beside the form loads again when this changes.
            'version' => $this->entries->version($entry),
        ];
    }
}
