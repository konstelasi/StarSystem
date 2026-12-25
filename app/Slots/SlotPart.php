<?php

namespace App\Slots;

use App\Models\User;

/**
 * What a module shows in a slot.
 */
interface SlotPart
{
    /**
     * A built .js file in the module's assets folder.
     */
    public function script(): string;

    /**
     * The name the script exports the component under.
     */
    public function component(): string;

    /**
     * The data for the component, or null to show nothing. The slot shows it
     * to anyone who can open the page, so check here what $user may see.
     *
     * @return array<string, mixed>|null
     */
    public function props(Slot $slot, User $user): ?array;
}
