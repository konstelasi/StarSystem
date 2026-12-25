<?php

namespace App\Activity;

use App\Models\Activity;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Writes what happened to the install as a whole, such as an update or a
 * changed mail server. The rows belong to no site, so no site's Activity
 * page shows them.
 *
 * Like the activity log, a failure is reported and swallowed.
 */
class InstallLog
{
    /**
     * @param  array<string, mixed>  $with
     */
    public function record(string $action, ?string $subject = null, array $with = [], ?User $actor = null): void
    {
        $actor ??= Auth::user();

        try {
            // Without model events, or the current site would be filled in.
            Activity::withoutEvents(fn () => (new Activity)->forceFill([
                'tenant_id' => null,
                'actor_id' => $actor?->id,
                'actor_name' => $actor?->name,
                'action' => $action,
                'subject_label' => $subject === null ? null : mb_substr($subject, 0, 255),
                'properties' => $with === [] ? null : $with,
                'ip_address' => request()->ip(),
            ])->save());
        } catch (Throwable $e) {
            report($e);
        }
    }
}
