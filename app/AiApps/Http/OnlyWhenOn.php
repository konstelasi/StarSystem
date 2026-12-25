<?php

namespace App\AiApps\Http;

use App\AiApps\AiAppsSwitch;
use App\Sites\CurrentSite;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 404 on every address for AI apps while the site has them switched
 * off, so nobody can tell that they exist. Needs the site resolved first.
 */
class OnlyWhenOn
{
    public function __construct(
        private readonly CurrentSite $site,
        private readonly AiAppsSwitch $switch,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->site->has() && $this->switch->isOn(), 404);

        return $next($request);
    }
}
