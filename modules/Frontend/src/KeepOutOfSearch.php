<?php

namespace Modules\Frontend;

use App\Sites\CurrentSite;
use Illuminate\Foundation\Http\Events\RequestHandled;

/**
 * Asks search engines not to list a site whose owner switched that off. The
 * request goes with every public answer, uploaded files and pages that weren't
 * found included, which is why it listens for finished answers.
 */
final class KeepOutOfSearch
{
    public function __construct(
        private readonly CurrentSite $site,
        private readonly FrontendSettings $settings,
    ) {}

    public function handle(RequestHandled $event): void
    {
        if ($event->request->routeIs('home', 'frontend.*', 'files.show') && $this->site->has() && ! $this->settings->inSearch()) {
            $event->response->headers->set('X-Robots-Tag', 'noindex');
        }
    }
}
