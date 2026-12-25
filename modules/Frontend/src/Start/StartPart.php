<?php

namespace Modules\Frontend\Start;

use App\Models\User;
use App\Slots\Slot;
use App\Slots\SlotPart;

/**
 * The offer of a starter site on the dashboard, and where to go once it is
 * made.
 */
final class StartPart implements SlotPart
{
    public function __construct(
        private readonly StarterSite $starter,
        private readonly StartWriting $writing,
    ) {}

    public function script(): string
    {
        return 'site.js';
    }

    public function component(): string
    {
        return 'StartPart';
    }

    public function props(Slot $slot, User $user): ?array
    {
        if (! $this->starter->allows($user)) {
            return null;
        }

        $state = $this->starter->state();

        if ($state === 'none' || $state === 'closed') {
            return null;
        }

        return [
            'state' => $state,
            'start_url' => route('frontend.start', absolute: false),
            'close_url' => route('frontend.start.close', absolute: false),
            ...($state === 'done' ? $this->starter->links() : []),
            // A draft of more pages, once there is a place for them.
            'write' => $state === 'done' ? $this->writing->offer($user) : null,
        ];
    }
}
