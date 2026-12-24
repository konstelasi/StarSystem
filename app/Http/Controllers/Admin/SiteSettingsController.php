<?php

namespace App\Http\Controllers\Admin;

use App\Access\Ability;
use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSiteSettingsRequest;
use App\Sites\CurrentSite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The site's name and the domains it answers to. It is part of the core, so
 * an install with no public pages has it too.
 */
class SiteSettingsController extends Controller
{
    public function __construct(
        private readonly CurrentSite $site,
        private readonly ActivityLog $activity,
    ) {}

    public function edit(Request $request): Response
    {
        $site = $this->site->get();

        return Inertia::render('admin/SiteSettings', [
            'siteName' => $site->name,
            'domains' => $site->domains,
            'mainDomain' => $site->mainDomain(),
            'currentHost' => $request->getHost(),
            'onlyListedAnswer' => (bool) config('starsystem.multisite'),
            'editable' => $request->user()?->can(Ability::SITE_UPDATE) ?? false,
        ]);
    }

    public function update(UpdateSiteSettingsRequest $request): RedirectResponse
    {
        $site = $this->site->get();
        $before = ['name' => $site->name, 'main' => $site->mainDomain(), 'domains' => $site->domains];
        $domains = $request->domains();

        $site->update(['name' => $request->string('name')->toString(), 'domains' => $domains]);

        $sorted = fn (array $list) => collect($list)->sort()->values()->all();
        $changes = [
            ...($before['name'] === $site->name ? [] : ['name' => $site->name]),
            ...($before['main'] === $site->mainDomain() ? [] : ['main_domain' => $site->mainDomain()]),
            ...($sorted($before['domains']) === $sorted($domains) ? [] : ['domains' => $domains]),
        ];

        if ($changes !== []) {
            $this->activity->record(ActivityAction::SITE_UPDATED, null, $changes);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Site settings saved.']);

        return to_route('admin.site-settings.edit');
    }
}
