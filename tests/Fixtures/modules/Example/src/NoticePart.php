<?php

namespace Modules\Example;

use App\Models\User;
use App\Slots\Slot;
use App\Slots\SlotPart;

class NoticePart implements SlotPart
{
    public function script(): string
    {
        return 'components.js';
    }

    public function component(): string
    {
        return 'ExampleNotice';
    }

    public function props(Slot $slot, User $user): ?array
    {
        return ['message' => "The example module is running for {$user->name}."];
    }
}
