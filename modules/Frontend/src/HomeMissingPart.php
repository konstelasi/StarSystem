<?php

namespace Modules\Frontend;

use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\Slots\Slot;
use App\Slots\SlotPart;
use Modules\Frontend\Start\StarterSite;

/**
 * On the dashboard, that visitors find no home page. It is for who may see the
 * Website page or change it.
 */
final class HomeMissingPart implements SlotPart
{
    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly HomePage $home,
        private readonly StarterSite $starter,
        private readonly PublicAccess $public,
    ) {}

    public function script(): string
    {
        return 'messages.js';
    }

    public function component(): string
    {
        return 'HomeMissing';
    }

    public function props(Slot $slot, User $user): ?array
    {
        if (! ($user->can('frontend.view') || $user->can('frontend.update'))) {
            return null;
        }

        $root = null;

        foreach ($this->settings->rows() as $row) {
            if ($row->isRoot()) {
                $root = $row;
            }
        }

        // While the starter site is offered or being made, its box says what to do.
        if ($root === null || in_array($this->starter->state(), ['offer', 'working'], true) || $this->home->isShown()) {
            return null;
        }

        return [
            'address' => $root->homeSlug ?? '',
            // Published or not, visitors see no page of a private model.
            'private' => $this->public->forModel($root->modelId) === null,
            'url' => $user->can('frontend.view')
                ? route('admin.module-pages.show', ['module' => 'frontend', 'page' => 'site'], false)
                : null,
        ];
    }
}
