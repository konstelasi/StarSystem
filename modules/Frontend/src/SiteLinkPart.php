<?php

namespace Modules\Frontend;

use App\Entries\EntryManager;
use App\Http\AddressConflicts;
use App\Models\SchemaField;
use App\Models\User;
use App\Slots\EntryFormSlot;
use App\Slots\Slot;
use App\Slots\SlotPart;
use Illuminate\Support\Str;

/**
 * A link from the form of an entry to its page on the site. Whether there is
 * such a page is asked of the router visitors go through, so a draft, an entry
 * in the trash, a private model or a model without an address has no link.
 */
final class SiteLinkPart implements SlotPart
{
    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly FrontendRouter $router,
        private readonly EntryPresenter $presenter,
        private readonly EntryManager $entries,
        private readonly AddressConflicts $conflicts,
    ) {}

    public function script(): string
    {
        return 'link.js';
    }

    public function component(): string
    {
        return 'SiteLink';
    }

    public function props(Slot $slot, User $user): ?array
    {
        if (! $slot instanceof EntryFormSlot || $slot->entryId === null) {
            return null;
        }

        foreach ($this->settings->routes() as $route) {
            if ($route->modelId === $slot->model->id) {
                return $this->link($slot, $route, $slot->entryId);
            }
        }

        return null;
    }

    /**
     * @return array{url: string}|null
     */
    private function link(EntryFormSlot $slot, FrontendRoute $route, int $entryId): ?array
    {
        /** @var SchemaField|null $field */
        $field = $slot->model->fields->firstWhere('id', $route->slugField);
        $slug = $field === null ? null : $this->entries->get($slot->model, $entryId)?->fields[$field->key] ?? null;

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $url = $this->presenter->address($route, $slug);
        $path = trim(Str::after($url, url('/')), '/');

        // An older entry may hold an address that a page of StarSystem or of
        // another module answers, and the public pages come after those.
        if ($this->conflicts->uses(Str::before($path, '/'))) {
            return null;
        }

        // The address may lead to a list or to another entry with the same slug.
        return $this->router->resolve($path)->entry?->id === $entryId ? ['url' => $url] : null;
    }
}
