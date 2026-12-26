<?php

namespace Modules\Frontend;

use App\Entries\EntryManager;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicEntries;
use App\PublicAccess\PublicModel;
use App\Sites\CurrentSite;
use Generator;
use Illuminate\Support\Facades\Cache;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotIndexedException;
use StarDust\Exception\InvalidCursorException;
use StarDust\Read\Entry;
use StarDust\Read\SortDirection;
use StarDust\Read\SortSpec;

/**
 * The list of a site's public pages for search engines. /sitemap.xml names the
 * other files, one for the home page and the lists, and one or more for the
 * entries at each address:
 *
 *     /sitemap.main.xml    /sitemap.1.xml (the root address)    /sitemap.blog.1.xml
 *
 * A file is read from the entries whenever it is asked for, so an entry leaves
 * it the moment it stops being public. Only where one file ends and the next
 * begins is remembered, and that is worked out after /sitemap.xml has been
 * sent. Until then the last file holds everything that is left.
 */
final class Sitemap
{
    /** How many entries a file holds when it is divided off. */
    private const PER_FILE = 5000;

    /** The most addresses a file may hold, by the rules for sitemaps. */
    private const MOST = 50000;

    /** Entries per read, the most StarDust gives at once. */
    private const BATCH = 1000;

    /** Entries per read, and reads at most, to tell whether an address has a page. */
    private const LOOK = 100;

    private const LOOKS = 5;

    /** Hosts cut a request off at 30 seconds, so a file stops well before. */
    private const SECONDS = 15;

    /** The most time spent on dividing, once an hour. */
    private const DIVIDING_SECONDS = 5;

    /** @var array<int, SchemaModel|null> */
    private array $models = [];

    /** @var array<string, string> By the id of the field that holds a route's address. */
    private array $slugKeys = [];

    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly FrontendRouter $router,
        private readonly PublicAccess $access,
        private readonly PublicEntries $public,
        private readonly EntryManager $entries,
        private readonly MainAddress $address,
        private readonly CurrentSite $site,
    ) {}

    public function index(): string
    {
        $routes = $this->settings->routes();
        $names = ['main'];

        foreach ($routes as $route) {
            // An address with no page to list has no file either.
            if ($this->hasEntries($routes, $route)) {
                foreach (range(1, count($this->divisions($route)) + 1) as $number) {
                    $names[] = ($route->isRoot() ? '' : $route->path.'.').$number;
                }
            }
        }

        return $this->xml('sitemapindex', array_map(
            fn (string $name) => '<sitemap>'.$this->location($this->address->to("sitemap.{$name}.xml")).'</sitemap>',
            $names,
        ));
    }

    /**
     * One of the other files by the name between the dots, or null when the
     * site has no such file.
     */
    public function file(string $name): ?string
    {
        $routes = $this->settings->routes();

        if ($name === 'main') {
            $lists = array_filter($routes, fn (FrontendRoute $route) => $route->list);
            $pages = [$this->address->to(), ...array_map(fn (FrontendRoute $route) => $this->address->to($route->path), array_values($lists))];

            return $this->xml('urlset', array_map(fn (string $page) => '<url>'.$this->location($page).'</url>', $pages));
        }

        if (preg_match('/^(?:([a-z0-9-]+)\.)?([1-9][0-9]{0,5})$/', $name, $parts) !== 1) {
            return null;
        }

        $number = (int) $parts[2];

        foreach ($routes as $route) {
            if ($route->path === $parts[1]) {
                return $number <= count($this->divisions($route)) + 1 ? $this->entriesFile($routes, $route, $number) : null;
            }
        }

        return null;
    }

    /**
     * Works out where the files of a large site end, a few seconds at a time
     * and at most once an hour. The next run goes on where this one stopped.
     */
    public function divide(int $perFile = self::PER_FILE): void
    {
        if (! Cache::add('frontend:sitemap:'.$this->site->tenantId().':divided', true, now()->addHour())) {
            return;
        }

        $until = microtime(true) + self::DIVIDING_SECONDS;

        foreach ($this->settings->routes() as $route) {
            $divisions = $this->divisions($route);

            while (($next = $this->nextDivision($route, end($divisions) ?: null, $perFile, $until)) !== null) {
                $divisions[] = $next;
                Cache::put($this->key($route), $divisions, now()->addDays(30));
            }
        }
    }

    /**
     * The end of the file that begins after $previous, or null when what is
     * left still fits in one, or time is up.
     *
     * @param  array{cursor: string, last: int}|null  $previous
     * @return array{cursor: string, last: int}|null
     */
    private function nextDivision(FrontendRoute $route, ?array $previous, int $perFile, float $until): ?array
    {
        $seen = 0;
        $last = null;

        try {
            foreach ($this->pages($route, $previous['cursor'] ?? null, min(self::BATCH, $perFile)) as [$rows, $next]) {
                $seen += count($rows);
                $last = $rows === [] ? $last : $rows[count($rows) - 1]->id;

                if ($next === null || microtime(true) >= $until) {
                    return null;
                }

                if ($seen >= $perFile && $last !== null) {
                    return ['cursor' => $next, 'last' => $last];
                }
            }
        } catch (InvalidCursorException) {
            Cache::forget($this->key($route));
        }

        return null;
    }

    /**
     * @param  list<FrontendRoute>  $routes
     */
    private function entriesFile(array $routes, FrontendRoute $route, int $number): ?string
    {
        $divisions = $this->divisions($route);
        $last = $divisions[$number - 1]['last'] ?? PHP_INT_MAX;
        $until = microtime(true) + self::SECONDS;
        $urls = [];

        try {
            foreach ($this->pages($route, $divisions[$number - 2]['cursor'] ?? null, self::BATCH) as [$rows]) {
                foreach ($rows as $row) {
                    if ($row->id > $last || count($urls) >= self::MOST) {
                        break 2;
                    }

                    if ($this->listed($routes, $route, $row)) {
                        $changed = $this->entries->savedAt($row) ?? $row->createdAt;
                        $urls[] = '<url>'.$this->location($this->address->to(ltrim($route->path.'/'.$this->slug($route, $row), '/')))
                            .'<lastmod>'.$changed->format(DATE_ATOM).'</lastmod></url>';
                    }
                }

                if (microtime(true) >= $until) {
                    break;
                }
            }
        } catch (InvalidCursorException) {
            // StarDust no longer knows its own mark, so the files are divided anew.
            Cache::forget($this->key($route));

            return null;
        }

        return $this->xml('urlset', $urls);
    }

    /**
     * Whether an address has a file to name. After a few reads without a page
     * to list, a section with more to read is named anyway, since an empty
     * file does no harm and a missing one hides its pages.
     *
     * @param  list<FrontendRoute>  $routes
     */
    private function hasEntries(array $routes, FrontendRoute $route): bool
    {
        $reads = 0;

        foreach ($this->pages($route, null, self::LOOK) as [$rows, $next]) {
            foreach ($rows as $row) {
                if ($this->listed($routes, $route, $row)) {
                    return true;
                }
            }

            if (++$reads >= self::LOOKS) {
                return $next !== null;
            }
        }

        return false;
    }

    /**
     * Whether an entry goes in its address's file. The home page is in the
     * main one.
     *
     * @param  list<FrontendRoute>  $routes
     */
    private function listed(array $routes, FrontendRoute $route, Entry $row): bool
    {
        $slug = $this->slug($route, $row);

        return $this->router->hasPage($routes, $route, $slug) && ! ($route->isRoot() && $slug === $route->homeSlug);
    }

    /**
     * The address's public entries from $cursor on, oldest first, so a new one
     * never moves those before it to another file.
     *
     * @return Generator<int, array{list<Entry>, string|null}>
     */
    private function pages(FrontendRoute $route, ?string $cursor, int $size): Generator
    {
        $model = $this->model($route);
        $public = $model === null ? null : $this->access->forModel($model);

        if ($model === null || $public === null) {
            return;
        }

        do {
            $page = $this->read($model, $public, $route, $cursor, $size);
            $cursor = $page[1] ?? null;

            if ($page !== null) {
                yield $page;
            }
        } while ($cursor !== null);
    }

    /**
     * @return array{list<Entry>, string|null}|null
     */
    private function read(SchemaModel $model, PublicModel $public, FrontendRoute $route, ?string $cursor, int $size): ?array
    {
        try {
            $page = $this->public->page($model, $public, $cursor, $size, sort: SortSpec::byId(SortDirection::Asc), select: [$this->slugKey($route), EntryManager::SAVED_AT_FIELD]);
        } catch (FieldNotIndexedException|FieldNotFilterableException $e) {
            report($e);

            return null;
        }

        return [$page->rows, $page->nextCursor?->opaque];
    }

    private function slug(FrontendRoute $route, Entry $row): string
    {
        $slug = $row->fields[$this->slugKey($route)] ?? '';

        return is_string($slug) ? $slug : '';
    }

    private function slugKey(FrontendRoute $route): string
    {
        // Kept, since it is asked twice for every entry of a file.
        return $this->slugKeys[$route->slugField] ??= $this->model($route)?->fields->firstWhere('id', $route->slugField)->key ?? '';
    }

    private function model(FrontendRoute $route): ?SchemaModel
    {
        return $this->models[$route->modelId] ??= SchemaModel::query()->with('fields')->find($route->modelId);
    }

    /**
     * Where each file of an address but the last one ends: the mark that the
     * next one is read from, and the last entry before it.
     *
     * @return list<array{cursor: string, last: int}>
     */
    private function divisions(FrontendRoute $route): array
    {
        $saved = Cache::get($this->key($route));

        return array_values(array_filter(
            is_array($saved) ? $saved : [],
            fn (mixed $end) => is_array($end) && is_string($end['cursor'] ?? null) && is_int($end['last'] ?? null),
        ));
    }

    private function key(FrontendRoute $route): string
    {
        return 'frontend:sitemap:'.$this->site->tenantId().':'.$route->modelId;
    }

    private function location(string $address): string
    {
        return '<loc>'.htmlspecialchars($address, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</loc>';
    }

    /**
     * @param  list<string>  $items
     */
    private function xml(string $root, array $items): string
    {
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<{$root} xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
            .implode('', array_map(fn (string $item) => $item."\n", $items))."</{$root}>\n";
    }
}
