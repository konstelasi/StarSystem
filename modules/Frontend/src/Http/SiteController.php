<?php

namespace Modules\Frontend\Http;

use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Http\Controllers\Controller;
use App\Sites\CurrentSite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\ThemeManager;

/**
 * Saves the Site page: the theme, and the address table. Which models are
 * public is chosen under Public access.
 */
class SiteController extends Controller
{
    public function __construct(
        private readonly ThemeManager $themes,
        private readonly FrontendSettings $settings,
        private readonly CurrentSite $site,
        private readonly ActivityLog $activity,
    ) {}

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'theme' => ['nullable', 'string', 'max:64'],
            'routes' => ['present', 'array', 'max:50'],
            'routes.*' => ['array'],
        ]);

        $site = $this->site->get();
        $theme = $request->string('theme')->toString();
        $rows = $request->array('routes');
        $errors = [];

        if ($theme !== '' && $this->themes->find($theme) === null) {
            $errors['theme'] = 'Pick one of the installed themes.';
        }

        foreach ($this->settings->problems($rows) as $position => $messages) {
            $errors["routes.{$position}"] = implode(' ', array_unique($messages));
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $before = ['theme' => $site->theme, 'addresses' => $this->addresses()];

        $site->update(['theme' => $theme === '' ? null : $theme]);
        $this->settings->save($rows);

        $after = $this->addresses();

        $changes = [
            ...($before['theme'] === $site->theme ? [] : ['theme' => $site->theme ?? config()->string('starsystem.themes.default')]),
            ...($before['addresses'] === $after ? [] : ['addresses' => array_map(fn (array $route) => '/'.$route['path'], $after)]),
        ];

        if ($changes !== []) {
            $this->activity->record(ActivityAction::SITE_UPDATED, null, $changes);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Site saved.']);

        return to_route('admin.module-pages.show', ['module' => 'frontend', 'page' => 'site']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function addresses(): array
    {
        return array_map(fn (FrontendRoute $route) => $route->toArray(), $this->settings->rows());
    }
}
