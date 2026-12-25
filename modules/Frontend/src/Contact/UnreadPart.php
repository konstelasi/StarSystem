<?php

namespace Modules\Frontend\Contact;

use App\Models\User;
use App\Slots\Slot;
use App\Slots\SlotPart;

/**
 * On the dashboard, how many messages from visitors nobody has read, to those
 * who may read them.
 */
final class UnreadPart implements SlotPart
{
    public function script(): string
    {
        return 'messages.js';
    }

    public function component(): string
    {
        return 'UnreadMessages';
    }

    public function props(Slot $slot, User $user): ?array
    {
        if (! $user->can('frontend.messages')) {
            return null;
        }

        $count = VisitorMessage::query()->whereNull('read_at')->count();

        return $count === 0 ? null : [
            'count' => $count,
            'url' => route('admin.module-pages.show', ['module' => 'frontend', 'page' => 'messages'], false),
        ];
    }
}
