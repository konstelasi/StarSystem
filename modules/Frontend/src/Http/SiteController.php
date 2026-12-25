<?php

namespace Modules\Frontend\Http;

use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Files\File;
use App\Http\Controllers\Controller;
use App\Sites\CurrentSite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Modules\Frontend\BrandColor;
use Modules\Frontend\Business;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\OldAddresses;
use Modules\Frontend\PlainText;
use Modules\Frontend\SiteLogo;
use Modules\Frontend\ThemeManager;

/**
 * Saves the Website page: the theme, the logo and color, what the site says about itself and the
 * business behind it, the contact form, the address table, the order of the menu and the old addresses. Which models are public is
 * chosen under Public access.
 */
class SiteController extends Controller
{
    public function __construct(
        private readonly ThemeManager $themes,
        private readonly FrontendSettings $settings,
        private readonly CurrentSite $site,
        private readonly ActivityLog $activity,
        private readonly OldAddresses $oldAddresses,
    ) {}

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'theme' => ['nullable', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:'.FrontendSettings::MOST_DESCRIPTION],
            'assistants' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'boolean'],
            'business' => ['sometimes', 'array'],
            'business.address' => ['nullable', 'string', 'max:'.Business::MOST_ADDRESS],
            'business.phone' => ['nullable', 'string', 'max:'.Business::MOST_PHONE],
            'business.email' => ['nullable', 'string', 'max:'.Business::MOST_EMAIL],
            'business.hours' => ['nullable', 'string', 'max:'.Business::MOST_HOURS],
            'business.links' => ['nullable', 'string', 'max:2000'],
            'contact' => ['sometimes', 'array'],
            'contact.page' => ['nullable', 'string', 'max:120', 'regex:'.FrontendSettings::ADDRESS_PATTERN],
            'contact.email' => ['nullable', 'string', 'email', 'max:190'],
            'contact.note' => ['nullable', 'string', 'max:300'],
            'was' => ['sometimes', 'array'],
            'was.home' => ['nullable', 'string', 'max:120'],
            'was.contact' => ['nullable', 'string', 'max:120'],
            'logo' => ['nullable', 'uuid'],
            'color' => ['nullable', 'string', 'regex:'.BrandColor::PATTERN],
            'routes' => ['present', 'array', 'max:50'],
            'routes.*' => ['array'],
            'menu' => ['sometimes', 'array', 'max:60'],
            'menu.*' => ['string', 'regex:'.FrontendSettings::MENU_KEY_PATTERN],
            'old_addresses' => ['sometimes', 'nullable', 'string', 'max:200000'],
        ], messages: [
            'contact.page.regex' => "Write the page's address in lowercase letters, digits and single hyphens.",
            'color.regex' => 'Write the color as # and six digits or letters from a to f, such as #0b5c6b.',
            'menu.*.string' => 'The order of the menu names a line that can\'t be read. Reload the page and try again.',
            'menu.*.regex' => 'The order of the menu names a line that can\'t be read. Reload the page and try again.',
        ], attributes: [
            'business.address' => 'address',
            'business.phone' => 'phone',
            'business.email' => 'email',
            'business.hours' => 'opening hours',
            'business.links' => 'links',
            'contact.email' => 'email',
            'contact.note' => 'sentence',
            'menu' => 'order of the menu',
            'old_addresses' => 'old addresses',
        ]);

        $site = $this->site->get();
        $theme = $request->string('theme')->toString();
        $rows = $this->keepHomeAddress($request, $request->array('routes'));
        $errors = [];

        if ($theme !== '' && $this->themes->find($theme) === null) {
            $errors['theme'] = 'Pick one of the installed themes.';
        }

        $business = Business::fromInput($request->array('business'));
        $linkProblem = $business->linkProblem();

        if ($linkProblem !== null) {
            $errors['business.links'] = $linkProblem;
        }

        $logo = strtolower($request->string('logo')->toString());

        // The logo already chosen may since have gone to the trash, which
        // must not stop the rest of the page from being saved.
        if ($logo !== '' && $logo !== $this->settings->logo()) {
            $file = File::query()->where('uuid', $logo)->first();

            if ($file === null || ! SiteLogo::isPicture($file)) {
                $errors['logo'] = "Pick a picture from this site's files.";
            }
        }

        $contact = [
            'page' => $this->unlessLeftAlone($request, 'was.contact', $request->string('contact.page')->toString(), $this->settings->contact()['page']),
            'email' => $request->string('contact.email')->toString(),
            'note' => PlainText::oneLine($request->string('contact.note')->toString()),
        ];

        // Whoever chooses where messages are sent reads them, so choosing takes the right to.
        if ($request->exists('contact') && $contact['email'] !== '' && $contact['email'] !== $this->settings->contact()['email']
            && ! $request->user()?->can('frontend.messages')) {
            $errors['contact.email'] = 'Only someone who may read messages can choose where they are sent.';
        }

        foreach ($this->settings->problems($rows) as $position => $messages) {
            $errors["routes.{$position}"] = implode(' ', array_unique($messages));
        }

        $lines = $request->exists('old_addresses') ? $request->string('old_addresses')->toString() : null;
        $lineProblem = $lines === null ? null : ($this->oldAddresses->problems($lines)[0] ?? null);

        if ($lineProblem !== null) {
            $errors['old_addresses'] = $lineProblem;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // What a request leaves out stays as it is.
        $choices = [
            ...($request->exists('description') ? ['description' => PlainText::oneLine($request->string('description')->toString())] : []),
            ...($request->exists('assistants') ? ['assistants' => $request->boolean('assistants')] : []),
            ...($request->exists('search') ? ['search' => $request->boolean('search')] : []),
            ...($request->exists('business') ? ['business' => $business->toArray()] : []),
            ...($request->exists('contact') ? ['contact' => $contact] : []),
            ...($request->exists('logo') ? ['logo' => $logo === '' ? null : $logo] : []),
            ...($request->exists('color') ? ['color' => BrandColor::from($request->input('color'))?->hex] : []),
            ...($request->exists('menu') ? ['menu' => array_values(array_unique($request->array('menu')))] : []),
        ];

        $before = ['theme' => $site->theme, 'addresses' => $this->addresses(), 'found' => $this->found(), 'business' => $this->settings->business()->toArray(), 'contact' => $this->settings->contact(), 'look' => $this->look(), 'menu' => $this->settings->menu()];

        $site->update(['theme' => $theme === '' ? null : $theme]);
        $this->settings->save($rows, $choices);
        $linesBefore = $this->oldAddresses->list();

        if ($lines !== null) {
            $this->oldAddresses->replace($lines);
        }

        $after = $this->addresses();
        $this->oldAddresses->noteRoutes($before['addresses'], $after);

        $changes = [
            ...($before['theme'] === $site->theme ? [] : ['theme' => $site->theme ?? config()->string('starsystem.themes.default')]),
            ...array_filter($this->found(), fn (mixed $value, string $key) => $value !== $before['found'][$key], ARRAY_FILTER_USE_BOTH),
            ...array_filter($this->look(), fn (mixed $value, string $key) => $value !== $before['look'][$key], ARRAY_FILTER_USE_BOTH),
            // The details themselves stay out of the log.
            ...($before['business'] === $this->settings->business()->toArray() ? [] : ['business' => true]),
            ...($before['contact'] === $this->settings->contact() ? [] : ['contact' => true]),
            ...($before['menu'] === $this->settings->menu() ? [] : ['menu' => true]),
            ...($before['addresses'] === $after ? [] : ['addresses' => array_map(fn (array $route) => '/'.$route['path'], $after)]),
            ...($linesBefore === $this->oldAddresses->list() ? [] : ['old_addresses' => true]),
        ];

        if ($changes !== []) {
            $this->activity->record(ActivityAction::SITE_UPDATED, null, $changes);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Site saved.']);

        return to_route('admin.module-pages.show', ['module' => 'frontend', 'page' => 'site']);
    }

    /**
     * Renaming a page moves the settings that name it, which an open form
     * doesn't hear of. A field sent back as the form was loaded with it wasn't
     * the person's change, so what is saved stays.
     */
    private function unlessLeftAlone(Request $request, string $was, string $sent, string $saved): string
    {
        return $request->exists($was) && $sent === $request->string($was)->toString() ? $saved : $sent;
    }

    /**
     * @param  array<array-key, mixed>  $rows  The rows as submitted.
     * @return array<array-key, mixed>
     */
    private function keepHomeAddress(Request $request, array $rows): array
    {
        $root = collect($this->settings->rows())->first(fn (FrontendRoute $row) => $row->isRoot());

        foreach ($rows as $position => $row) {
            $sent = FrontendRoute::fromArray(is_array($row) ? $row : []);

            // Another model at the root has other pages, so its choice is the person's own.
            if ($root !== null && $sent->isRoot() && $sent->modelId === $root->modelId) {
                $home = $this->unlessLeftAlone($request, 'was.home', $sent->homeSlug ?? '', $root->homeSlug ?? '');
                $rows[$position]['home_slug'] = $home === '' ? null : $home;
            }
        }

        return $rows;
    }

    /**
     * @return array{logo: string|null, color: string|null}
     */
    private function look(): array
    {
        return ['logo' => $this->settings->logo(), 'color' => $this->settings->color()?->hex];
    }

    /**
     * What decides how search engines and AI assistants see the site.
     *
     * @return array<string, string|bool>
     */
    private function found(): array
    {
        return [
            'description' => $this->settings->description(),
            'assistants' => $this->settings->offersMarkdown(),
            'search' => $this->settings->inSearch(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function addresses(): array
    {
        return array_map(fn (FrontendRoute $route) => $route->toArray(), $this->settings->rows());
    }
}
