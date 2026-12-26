<?php

namespace Modules\Frontend;

use App\Files\File;
use App\Http\AddressConflicts;
use App\StarDust\StarDustService;
use Illuminate\Support\Str;
use Modules\Frontend\Blocks\NewestBlock;
use Modules\Frontend\Blocks\NewestEntries;

/**
 * What a visitor would trip over on the page of a saved entry: a link that
 * leads nowhere, a list of newest entries that isn't there, words left over
 * from a draft, and a picture that says nothing to someone who can't see it. It reads what the page would print, stops
 * nothing from being saved and never calls another site.
 */
class PageCheck
{
    private const MOST_PROBLEMS = 10;

    /** How many different links are followed, since each asks the database. */
    private const MOST_LINKS = 20;

    /** How long links are followed for, since the form is waiting. */
    private const MOST_MILLISECONDS = 500;

    /** The longest address quoted in a sentence, in characters. */
    private const MOST_QUOTED = 100;

    /** Other square brackets are left alone, since people write with them. */
    private const LEFTOVER = '~\[\s*(?:your|insert|add|nama|isi|masukkan)(?!\p{L})[^\[\]]{0,50}\]|\blorem\s+ipsum\b~iu';

    /** Whether the check at hand left links unfollowed. */
    private bool $cut = false;

    /** What the links of the check at hand were followed with, read for the first that needed it. */
    private ?AddressedModels $read = null;

    public function __construct(
        private readonly EntryPresenter $presenter,
        private readonly FrontendRouter $router,
        private readonly OldAddresses $oldAddresses,
        private readonly AddressConflicts $conflicts,
        private readonly NewestEntries $newest,
        private readonly StarDustService $stardust,
    ) {}

    /**
     * @param  bool  $sayWhenCut  Whether to end with a sentence when not every link was followed, for a
     *                            reader who would otherwise take silence to mean that they all work.
     * @return list<string> One sentence for each problem, links first.
     */
    public function problems(FrontendMatch $match, bool $sayWhenCut = false): array
    {
        $this->cut = false;
        $this->read = null;
        [$model, $route, $entry] = [$match->model, $match->route, $match->entry];

        if ($model === null || $route === null || $entry === null) {
            return [];
        }

        $page = $this->presenter->present($entry, $model, $route);
        $found = ['links' => [], 'words' => [PlainText::oneLine($page->title)], 'pictures' => []];
        $lists = [];

        foreach ($page->fields() as $field) {
            $this->read($page, $field, $found);

            foreach ($page->blocks($field['key']) as $block) {
                if ($block->type === NewestBlock::KEY) {
                    $lists[] = PlainText::oneLine($block->text('list'));
                }

                foreach ($block->fields() as $value) {
                    $this->read($block, $value, $found);
                }
            }
        }

        // Each link asks what the models of the site are like, which stands still while they are followed.
        $links = $this->stardust->describingOnce(
            fn () => $this->linkProblems($found['links'], (string) $this->oldAddresses->ownPath($page->url), $match->routes),
        );

        $problems = array_slice(array_values(array_unique([
            ...$links,
            ...$this->listProblems($lists),
            ...$this->wordProblems($found['words']),
            ...array_map(
                fn (string $name) => "The picture {$name} has no alternative text, which is read aloud to people who can't see it.",
                $found['pictures'],
            ),
        ])), 0, self::MOST_PROBLEMS);

        // Added after the list is cut to size, so it is never the one left out.
        return $sayWhenCut && $this->cut
            ? [...$problems, 'Not every link on this page was followed, so check the others by hand.']
            : $problems;
    }

    /**
     * Adds the links, words and pictures without alternative text of one value.
     *
     * @param  array{key: string, type: string}  $field
     * @param  array{links: list<string>, words: list<string>, pictures: list<string>}  $found
     */
    private function read(PresentedEntry|PresentedBlock $of, array $field, array &$found): void
    {
        ['key' => $key, 'type' => $type] = $field;

        // A blocks field is read one block at a time, by the caller.
        if ($type === 'file') {
            foreach ($of->files($key) as $file) {
                if ($file->isImage && trim($file->alt) === '') {
                    $found['pictures'][] = $file->name;
                }
            }
        } elseif ($type === 'url') {
            $found['links'][] = $of->href($key);
        } elseif ($type === 'rich_text') {
            $this->readRichText((string) $of->html($key), $found);
        } elseif ($type !== 'blocks') {
            $found['words'][] = PlainText::oneLine($of->text($key));
        }
    }

    /**
     * @param  string  $html  Already cleaned by HtmlCleaner, so every attribute is in double quotes.
     * @param  array{links: list<string>, words: list<string>, pictures: list<string>}  $found
     */
    private function readRichText(string $html, array &$found): void
    {
        $found['words'][] = PlainText::fromHtml($html);

        preg_match_all('~<a\b[^>]*?\shref="([^"]*)"~i', $html, $links);
        array_push($found['links'], ...array_map($this->decoded(...), $links[1]));

        preg_match_all('~<img\b[^>]*>~i', $html, $tags);

        foreach ($tags[0] as $tag) {
            if (preg_match('~\salt="([^"]*)"~', $tag, $alt) === 1 && trim($this->decoded($alt[1])) !== '') {
                continue;
            }

            $source = preg_match('~\ssrc="([^"]+)"~', $tag, $src) === 1 ? $this->decoded($src[1]) : '';
            $name = rawurldecode(basename((string) parse_url($source, PHP_URL_PATH)));

            if ($name !== '') {
                $found['pictures'][] = $name;
            }
        }
    }

    /**
     * A block that names no list shows nothing at all, not even its heading.
     *
     * @param  list<string>  $lists
     * @return list<string>
     */
    private function listProblems(array $lists): array
    {
        $missing = array_filter(array_unique($lists), fn (string $list) => $list !== '' && ! $this->newest->hasList($list));

        return array_values(array_map(
            fn (string $list) => 'The block Entries from a list names '.PlainText::cut($list, self::MOST_QUOTED).", a list that this website doesn't have.",
            $missing,
        ));
    }

    /**
     * @param  list<string>  $links
     * @param  string  $own  The path of the page itself, which a draft links to before it is public.
     * @param  list<FrontendRoute>  $routes
     * @return list<string>
     */
    private function linkProblems(array $links, string $own, array $routes): array
    {
        $links = array_filter(array_unique($links), fn (string $link) => $link !== '' && preg_match('~\A(?:tel|mailto):~i', $link) !== 1);
        $problems = [];
        $until = now()->addMilliseconds(self::MOST_MILLISECONDS);
        $this->cut = count($links) > self::MOST_LINKS;

        foreach (array_slice($links, 0, self::MOST_LINKS) as $link) {
            // More than this is never shown.
            if (count($problems) === self::MOST_PROBLEMS) {
                break;
            }

            if (now()->greaterThan($until)) {
                $this->cut = true;

                break;
            }

            $problem = $this->linkProblem($link, $own, $routes);

            if ($problem !== null) {
                // Two long links can be quoted the same way, which is one sentence.
                $problems[$problem] = $problem;
            }
        }

        return array_values($problems);
    }

    /**
     * @param  list<FrontendRoute>  $routes
     */
    private function linkProblem(string $link, string $own, array $routes): ?string
    {
        $quoted = PlainText::cut($link, self::MOST_QUOTED);
        $leftover = "The link {$quoted} was left over from an example.";

        if ($link === '#') {
            return $leftover;
        }

        // A place on the same page.
        if (str_starts_with($link, '#') || str_starts_with($link, '?')) {
            return null;
        }

        $address = $this->absolute($link, $own);
        $path = $this->oldAddresses->ownPath($address);

        if ($path === null) {
            $host = rtrim(strtolower((string) parse_url($address, PHP_URL_HOST)), '.');

            return preg_match('~(\A|\.)example\.(com|org)\z~', $host) === 1 ? $leftover : null;
        }

        return $path === $own || $this->isThere($path, $routes) ? null : "The link {$quoted} leads to no page that visitors can open.";
    }

    /**
     * The link as a browser on the page would read it: in full, or a path from
     * the root of the site.
     */
    private function absolute(string $link, string $own): string
    {
        // Two slashes start the address of a site, not a page of this one.
        if (str_starts_with($link, '//')) {
            return "https:{$link}";
        }

        if (preg_match('~\A[a-z][a-z0-9+.-]*:~i', $link) === 1) {
            return $link;
        }

        if (str_starts_with($link, '/')) {
            // StarSystem may live in a folder, which its own paths leave out.
            $base = rtrim((string) parse_url(url('/'), PHP_URL_PATH), '/');

            return $base !== '' && str_starts_with($link, "{$base}/") ? substr($link, strlen($base)) : $link;
        }

        // A link without a slash in front starts where the page is.
        $folder = explode('/', $own);
        array_pop($folder);

        while (preg_match('~\A\.\.?/~', $link, $dots) === 1) {
            if ($dots[0] === '../') {
                array_pop($folder);
            }

            $link = substr($link, strlen($dots[0]));
        }

        return '/'.implode('/', [...$folder, $link]);
    }

    /**
     * Whether a visitor who follows a path of this site gets something.
     *
     * @param  list<FrontendRoute>  $routes
     */
    private function isThere(string $path, array $routes): bool
    {
        $first = Str::before($path, '/');

        if ($first === 'files') {
            $uuid = explode('/', $path)[1] ?? '';

            return $uuid !== '' && File::query()->where('uuid', $uuid)->exists();
        }

        if ($this->conflicts->uses($first)) {
            return true;
        }

        // A list is there whatever it holds, so its entries aren't read.
        foreach ($routes as $route) {
            if ($route->list && $route->path === $path) {
                return true;
            }
        }

        return $this->router->resolve($path, routes: $routes, read: $this->read ??= $this->router->read($routes))->found()
            || $this->oldAddresses->leadsTo($path) !== null;
    }

    /**
     * @param  list<string>  $texts
     * @return list<string>
     */
    private function wordProblems(array $texts): array
    {
        $problems = [];

        foreach ($texts as $text) {
            preg_match_all(self::LEFTOVER, $text, $leftovers);

            foreach ($leftovers[0] as $words) {
                $problems[] = "The page still says \"{$words}\".";
            }
        }

        return $problems;
    }

    private function decoded(string $attribute): string
    {
        return html_entity_decode($attribute, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
