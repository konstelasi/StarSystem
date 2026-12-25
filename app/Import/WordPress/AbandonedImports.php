<?php

namespace App\Import\WordPress;

use App\Models\Site;
use App\Models\WordPressImport;
use App\Sites\CurrentSite;
use App\StarDust\TickPause;
use Throwable;

/**
 * The scheduled run's share of an import: one that no browser has moved for
 * a while gets one longer slice a minute, whichever site it belongs to.
 */
final class AbandonedImports
{
    /** A browser at work saves progress far more often than this. */
    private const AFTER_SECONDS = 45;

    private const SECONDS = 15;

    public function __construct(
        private readonly CurrentSite $site,
        private readonly TickPause $pause,
    ) {}

    public function step(): void
    {
        // An update is swapping files or migrating.
        if ($this->pause->active()) {
            return;
        }

        $import = WordPressImport::withoutGlobalScope('site')
            ->whereIn('status', WordPressImport::ACTIVE)
            ->where('updated_at', '<', now()->subSeconds(self::AFTER_SECONDS))
            ->orderBy('updated_at')
            ->first();

        if ($import === null) {
            return;
        }

        $before = $this->site->has() ? $this->site->get() : null;
        $this->site->set(Site::findOrFail($import->tenant_id));

        try {
            app(ImportRunner::class)->step($import, self::SECONDS);
        } catch (Throwable $e) {
            report($e);
            // To the back of the line, so it can't hold up the others.
            $import->touch();
        } finally {
            $before === null ? $this->site->forget() : $this->site->set($before);
        }
    }
}
