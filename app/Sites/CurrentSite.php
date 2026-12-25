<?php

namespace App\Sites;

use App\Models\Site;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The site the current request (or job) works on. Everything site-scoped
 * reads its tenant from here, and fails loudly when there is none rather
 * than falling back to a site the caller didn't choose.
 */
class CurrentSite
{
    private ?Site $site = null;

    public function set(Site $site): void
    {
        $this->site = $site;
    }

    public function get(): Site
    {
        return $this->site ?? throw new LogicException('No current site. Resolve one (ResolveSite middleware, or CurrentSite::set() in jobs and commands) before touching site data.');
    }

    public function tenantId(): int
    {
        return $this->get()->id;
    }

    /**
     * The one way to write the site's settings. Every feature keeps its part
     * in the same column, and the copy this request holds may be old by now,
     * so $change gets what is stored under a lock and changes only its own key.
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $change
     */
    public function changeSettings(Closure $change): void
    {
        $settings = DB::transaction(function () use ($change): array {
            $fresh = Site::query()->lockForUpdate()->findOrFail($this->tenantId());
            $new = $change($fresh->settings ?? []);
            $fresh->update(['settings' => $new]);

            return $new;
        });

        // The same object, since others already hold it.
        $this->get()->setAttribute('settings', $settings)->syncOriginalAttribute('settings');
    }

    public function has(): bool
    {
        return $this->site !== null;
    }

    public function forget(): void
    {
        $this->site = null;
    }
}
