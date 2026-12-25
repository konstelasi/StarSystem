<?php

namespace Modules\Frontend;

use App\Entries\EntryChange;
use App\Entries\EntryManager;
use App\Entries\EntryVersions;
use App\Entries\EntryWritten;
use App\Http\AddressConflicts;
use App\Models\EntryVersion;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicEntries;
use App\PublicAccess\PublishRule;
use App\Sites\CurrentSite;
use Illuminate\Support\Facades\DB;

/**
 * Where an address that shows nothing should lead. A page that exists always
 * wins, so this is asked only when the router found none.
 *
 * Three things can answer, in this order: a line the owner wrote, an entry
 * that had this address before it was renamed, and, for an address nothing
 * here had, the one published entry that has the same last part, so
 * "2024/05/hello" finds "blog/hello".
 */
final class OldAddresses
{
    public const MOST_LINES = 500;

    private const MOST_PATH = 191;

    private const MOST_TARGET = 500;

    /** How many versions are read to find that an address was once public. */
    private const MOST_VERSIONS = 20;

    /** How many rows of the address table a last part is looked for in. */
    private const MOST_ROUTES = 5;

    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly FrontendRouter $router,
        private readonly EntryPresenter $presenter,
        private readonly AddressLookup $lookup,
        private readonly PublicAccess $access,
        private readonly PublicEntries $public,
        private readonly PublishRule $publishing,
        private readonly EntryManager $entries,
        private readonly EntryVersions $versions,
        private readonly AddressConflicts $conflicts,
        private readonly CurrentSite $site,
    ) {}

    /**
     * An address as it is kept and compared: decoded, lowercase, without a
     * query or slashes at either end. Empty for the home page and for bytes
     * that aren't text.
     */
    public function tidy(string $path): string
    {
        $path = trim(rawurldecode(explode('?', $path, 2)[0]), "/ \t\r\n");

        return mb_check_encoding($path, 'UTF-8') ? mb_strtolower($path) : '';
    }

    /**
     * The full address to send a visitor of this path to, or null. It is
     * never the path that was asked for.
     */
    public function leadsTo(string $path): ?string
    {
        $tidied = $this->tidy($path);

        if ($tidied === '' || mb_strlen($tidied) > self::MOST_PATH || $this->hasControls($tidied)) {
            return null;
        }

        $row = OldAddress::query()->where('path', $tidied)->first();

        if ($row !== null && $row->target !== null) {
            return $this->written($row->target);
        }

        // An entry that had this address may only be offline for a while, so
        // its visitors are not handed to a namesake for good.
        $address = $row === null ? $this->sameName($tidied) : $this->presentAddress($row);

        return $address === null || $address === url(trim(rawurldecode($path), '/')) ? null : $this->forHeader($address);
    }

    /**
     * Remembers the former address of a renamed entry that was public there,
     * and forgets what led to an entry that is deleted for good.
     */
    public function note(EntryWritten $event): void
    {
        if ($event->change === EntryChange::Deleted) {
            OldAddress::query()->where('model_id', $event->model->id)->where('entry_id', $event->entryId)->whereNull('target')->delete();
        }

        if ($event->change !== EntryChange::Updated) {
            return;
        }

        $routes = $this->settings->routes();
        $route = $this->routeOf($routes, $event->model->id);
        /** @var SchemaField|null $field */
        $field = $route === null ? null : $event->model->fields->firstWhere('id', $route->slugField);
        $entry = $field === null ? null : $this->entries->get($event->model, $event->entryId);

        if ($route === null || $field === null || $entry === null) {
            return;
        }

        $before = $this->versions->find($event->model, $entry->id, $this->entries->version($entry) - 1);

        if ($before === null || ! isset($before->changed_fields[$field->id])) {
            return;
        }

        $old = $before->held($field)['value'];

        if (is_string($old) && $this->router->hasPage($routes, $route, $old) && $this->wasPublicAt($event->model, $field, $before, $old)) {
            $path = $this->pathOf($route, $old);
            $row = OldAddress::query()->firstOrNew(['path' => $path]);

            // The home page has no path, and what the owner wrote stays.
            if ($path !== '' && $row->target === null) {
                $row->fill(['model_id' => $event->model->id, 'entry_id' => $entry->id])->save();
            }
        }

        $new = $entry->fields[$field->key] ?? null;

        // The address shows the entry again, so there is nothing to lead from.
        // Another entry's memory stays: this one may be a draft.
        if (is_string($new) && $new !== '') {
            OldAddress::query()->where('path', $this->pathOf($route, $new))->whereNull('target')
                ->where('model_id', $event->model->id)->where('entry_id', $entry->id)->delete();
        }
    }

    /**
     * Remembers the address a model had before the Website page gave it another.
     * Such a row has the model and no entry.
     *
     * @param  list<array<string, mixed>>  $before  The rows of the address table before the save.
     * @param  list<array<string, mixed>>  $after
     */
    public function noteRoutes(array $before, array $after): void
    {
        $now = array_column($after, 'path', 'model_id');

        foreach ($before as ['model_id' => $model, 'path' => $path]) {
            if ($path !== '' && isset($now[$model]) && $now[$model] !== $path) {
                $row = OldAddress::query()->firstOrNew(['path' => $path]);

                // What the owner wrote stays.
                if ($row->target === null) {
                    $row->fill(['model_id' => $model, 'entry_id' => null])->save();
                }
            }
        }

        // An address that is a model's again leads nowhere else.
        OldAddress::query()->whereNull('entry_id')->whereNull('target')->whereIn('path', array_values($now))->delete();
    }

    /**
     * Whether anyone could read the entry while it had this address: at the
     * version given, or at an earlier one with the same address. A page is
     * often taken offline and saved before it is renamed.
     */
    private function wasPublicAt(SchemaModel $model, SchemaField $field, EntryVersion $before, string $old): bool
    {
        $version = $before;

        for ($read = 1; $version !== null && $version->held($field)['value'] === $old; $read++) {
            if ($this->publishing->wasPublished($model, $version)) {
                return true;
            }

            $version = $read < self::MOST_VERSIONS ? $this->versions->find($model, $version->entry_id, $version->version - 1) : null;
        }

        return false;
    }

    /**
     * The owner's lines, as the Website page edits them.
     */
    public function list(): string
    {
        return OldAddress::query()->whereNotNull('target')->orderBy('id')->get()
            // Whatever would split the line or cut the path short is encoded.
            ->map(fn (OldAddress $row) => '/'.preg_replace_callback('/[\s%?#]/u', fn (array $found) => rawurlencode($found[0]), $row->path).' '.$row->target)
            ->implode("\n");
    }

    /**
     * Puts these lines in place of the owner's earlier ones. Ask problems()
     * first. A remembered address that a line names gives way to the line.
     */
    public function replace(string $text): void
    {
        $lines = [];

        foreach ($this->lines($text) as [$old, $new]) {
            $lines[$this->tidy($old)] = $new;
        }

        // PHP makes a number of a key such as "2024", and the database would
        // then compare every path as a number.
        $paths = array_map(strval(...), array_keys($lines));

        DB::transaction(function () use ($lines, $paths) {
            OldAddress::query()->where(fn ($query) => $query->whereNotNull('target')->orWhereIn('path', $paths))->delete();

            foreach ($lines as $path => $target) {
                OldAddress::query()->create(['path' => (string) $path, 'target' => $target]);
            }
        });
    }

    /**
     * What is wrong with the owner's lines, each with its number.
     *
     * @return list<string>
     */
    public function problems(string $text): array
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            return ["The list has characters that can't be read. Paste it as plain text."];
        }

        $lines = $this->lines($text);

        if (count($lines) > self::MOST_LINES) {
            return ['Write at most '.self::MOST_LINES.' old addresses.'];
        }

        $olds = [];

        foreach ($lines as $number => $parts) {
            $olds[$this->tidy($parts[0])] ??= $number;
        }

        $problems = [];

        foreach ($lines as $number => $parts) {
            $problem = $this->problem($parts, $number, $olds);

            if ($problem !== null) {
                $problems[] = "Line {$number}: {$problem}";
            }
        }

        return $problems;
    }

    /**
     * @param  list<string>  $parts
     * @param  array<array-key, int>  $olds  The line each old address is first on.
     */
    private function problem(array $parts, int $number, array $olds): ?string
    {
        if (count($parts) !== 2 || ! str_starts_with($parts[0], '/')) {
            return 'write an old address and a new one, such as /old /new.';
        }

        [$old, $new] = $parts;
        $decoded = rawurldecode($old);
        $path = $this->tidy($old);

        if (strpbrk($old, '?#') !== false) {
            return "an old address can't have ? or # in it, since only what comes before is compared.";
        }

        if (! mb_check_encoding($decoded, 'UTF-8') || $this->hasControls($decoded)) {
            return "the old address has characters that can't be used.";
        }

        if ($path === '') {
            return "the home page can't be sent somewhere else.";
        }

        if (mb_strlen($path) > self::MOST_PATH) {
            return 'the old address is longer than '.self::MOST_PATH.' characters.';
        }

        if ($this->conflicts->reserved($path)) {
            return 'StarSystem keeps addresses that start with /'.explode('/', $path)[0].' for itself, so they can\'t be sent anywhere.';
        }

        if ($olds[$path] !== $number) {
            return "{$old} is on line {$olds[$path]} already.";
        }

        if (mb_strlen($new) > self::MOST_TARGET) {
            return 'the new address is longer than '.self::MOST_TARGET.' characters.';
        }

        if (! $this->isTarget($new)) {
            return 'write the new address as /page for a page of this site, or in full, starting with https://.';
        }

        $own = $this->ownPath($new);

        if ($own !== null && isset($olds[$own])) {
            return "{$new} is an old address too, so visitors would be sent around in a circle.";
        }

        return null;
    }

    /**
     * A page of this site, or a full https address. A browser reads "//" and
     * "\" as the start of another site's address, and resolves "." and ".."
     * before it asks, so none of those is taken for a page here.
     */
    private function isTarget(string $target): bool
    {
        if ($this->hasControls($target) || str_contains($target, '\\')) {
            return false;
        }

        if (str_starts_with($target, '/')) {
            if (str_starts_with($target, '//')) {
                return false;
            }
        } elseif (stripos($target, 'https://') !== 0 || (string) parse_url($target, PHP_URL_HOST) === '') {
            return false;
        }

        $own = $this->ownPath($target);

        return $own === null || array_intersect(explode('/', $own), ['.', '..']) === [];
    }

    /**
     * The path on this site that a target leads to, tidied and without a
     * Markdown ending, or null when it leads elsewhere.
     */
    private function ownPath(string $target): ?string
    {
        if (! str_starts_with($target, '/')) {
            $host = rtrim(strtolower(rawurldecode((string) parse_url($target, PHP_URL_HOST))), '.');

            if (! in_array($host, array_map(strtolower(...), [...$this->site->get()->domains, request()->getHost()]), true)) {
                return null;
            }

            // StarSystem may live in a folder, which its own paths leave out.
            $base = rtrim((string) parse_url(url('/'), PHP_URL_PATH), '/');
            $target = (string) parse_url($target, PHP_URL_PATH);

            if ($base !== '' && ! str_starts_with($target.'/', $base.'/')) {
                return null;
            }

            $target = substr($target, strlen($base));
        }

        $path = (string) preg_replace('~^index\.php(/|$)~', '', $this->tidy(explode('#', $target, 2)[0]));

        return trim(str_ends_with($path, '.md') ? substr($path, 0, -3) : $path, '/');
    }

    /**
     * The address an owner's line gives. A new address that has a line of its
     * own is not followed, so no list can lead in a circle, whatever domains
     * the site has been given since it was saved.
     */
    private function written(string $target): ?string
    {
        $own = $this->ownPath($target);

        if ($own !== null && OldAddress::query()->where('path', $own)->whereNotNull('target')->exists()) {
            return null;
        }

        return $this->forHeader(str_starts_with($target, '/') ? url($target) : $target);
    }

    /**
     * Where the entry that had this address is now, if anyone may read it.
     * For a model's former address it is where the model's list is now.
     */
    private function presentAddress(OldAddress $row): ?string
    {
        $routes = $this->settings->routes();
        $route = $this->routeOf($routes, (int) $row->model_id);
        $model = $route === null ? null : SchemaModel::query()->find($route->modelId);
        $public = $model === null ? null : $this->access->forModel($model);

        if ($route === null || $model === null || $public === null) {
            return null;
        }

        if ($row->entry_id === null) {
            return $route->list ? url($route->path) : null;
        }

        /** @var SchemaField|null $field */
        $field = $model->fields->firstWhere('id', $route->slugField);
        $entry = $field === null ? null : $this->public->find($model, $public, $row->entry_id);
        $slug = $entry === null ? null : $entry->fields[$field->key] ?? null;

        return is_string($slug) && $this->router->hasPage($routes, $route, $slug)
            ? $this->presenter->address($route, $slug)
            : null;
    }

    /**
     * The page of the one published entry whose address is the path's last
     * part. Null when none or several have it.
     *
     * An address under a model's own, present or former, such as
     * "blog/hello", is looked for in that model alone. The form of the address decides, never whether a
     * draft is there, which would tell that it exists.
     */
    private function sameName(string $path): ?string
    {
        $segments = explode('/', $path);
        $name = (string) preg_replace('/\.(html|htm|php)$/', '', end($segments));

        if (preg_match(FrontendSettings::ADDRESS_PATTERN, $name) !== 1) {
            return null;
        }

        $routes = $this->settings->routes();
        $found = [];

        $under = count($segments) === 2 ? $this->routesAt($routes, $segments[0]) : [];

        foreach ($under ?: array_slice($routes, 0, self::MOST_ROUTES) as $route) {
            $model = $this->router->hasPage($routes, $route, $name) ? SchemaModel::query()->find($route->modelId) : null;
            $public = $model === null ? null : $this->access->forModel($model);

            if ($model !== null && $public !== null && $this->lookup->bySlug($model, $public, $route, $name) !== null) {
                $found[] = $this->presenter->address($route, $name);
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * The rows of the model that is at this address, or was before the Website
     * page moved it.
     *
     * @param  list<FrontendRoute>  $routes
     * @return list<FrontendRoute>
     */
    private function routesAt(array $routes, string $path): array
    {
        $at = array_values(array_filter($routes, fn (FrontendRoute $route) => $route->path === $path));

        if ($at !== []) {
            return $at;
        }

        $former = OldAddress::query()->where('path', $path)->whereNull('entry_id')->whereNull('target')->first();
        $route = $former === null ? null : $this->routeOf($routes, (int) $former->model_id);

        return $route === null ? [] : [$route];
    }

    /**
     * The path an entry with this slug is at. Empty for the home page.
     */
    private function pathOf(FrontendRoute $route, string $slug): string
    {
        if (! $route->isRoot()) {
            return $route->path.'/'.$slug;
        }

        return $slug === $route->homeSlug ? '' : $slug;
    }

    /**
     * @param  list<FrontendRoute>  $routes
     */
    private function routeOf(array $routes, int $modelId): ?FrontendRoute
    {
        foreach ($routes as $route) {
            if ($route->modelId === $modelId) {
                return $route;
            }
        }

        return null;
    }

    /**
     * The lines that aren't empty, split at spaces and keyed by line number.
     *
     * @return array<int, non-empty-list<string>>
     */
    private function lines(string $text): array
    {
        $lines = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $index => $line) {
            $parts = preg_split('/\s+/u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            if ($parts !== []) {
                $lines[$index + 1] = $parts;
            }
        }

        return $lines;
    }

    private function hasControls(string $text): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', $text) === 1;
    }

    /**
     * A header holds plain ASCII, so anything else is percent-encoded.
     */
    private function forHeader(string $address): string
    {
        return (string) preg_replace_callback('/[^\x21-\x7E]+/', fn (array $found) => rawurlencode($found[0]), $address);
    }
}
