<?php

namespace Modules\Frontend\Http;

use App\Http\AddressConflicts;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Frontend\FrontendMatch;
use Modules\Frontend\FrontendRouter;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\MainAddress;
use Modules\Frontend\OldAddresses;
use Modules\Frontend\PageRenderer;

/**
 * The site's public pages. It asks FrontendRouter what an address leads to
 * and has PageRenderer draw it. Everything about how a page looks is the
 * theme's.
 *
 * These routes carry no session, cookies or CSRF, so a page is the same for
 * every visitor and can be kept for the next one.
 */
class FrontendController extends Controller
{
    public function __construct(
        private readonly FrontendRouter $router,
        private readonly PageRenderer $renderer,
        private readonly FrontendSettings $settings,
        private readonly AddressConflicts $conflicts,
        private readonly OldAddresses $oldAddresses,
        private readonly MainAddress $mainAddress,
    ) {}

    public function home(Request $request): Response
    {
        return $this->respond($request, '');
    }

    /**
     * Any address no other route answers. The folders and prefixes StarSystem
     * keeps for itself get the framework's plain 404, so a mistyped admin
     * address doesn't look like a page of the public site.
     */
    public function show(Request $request): Response
    {
        $path = trim($request->path(), '/');

        abort_if($this->conflicts->reserved($path), 404);

        return $this->respond($request, $path);
    }

    private function respond(Request $request, string $path): Response
    {
        $offered = $this->settings->offersMarkdown();
        $page = $offered ? $this->pageOfMarkdown($path) : null;
        $cursor = $request->query('after');
        $match = $this->router->resolve($page ?? $path, is_string($cursor) && $cursor !== '' ? $cursor : null);

        $headers = [
            'Cache-Control' => 'public, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // The same address can give either, so whoever keeps it has to
            // know what was asked for.
            ...($offered ? ['Vary' => 'Accept'] : []),
        ];

        // A page that exists always wins, so old addresses are asked about
        // only when there is none.
        if (! $match->found() && ($address = $this->oldAddresses->leadsTo($page ?? $path)) !== null) {
            return $this->movedTo($request, $page === null ? $address : $this->markdownAt($address), $headers);
        }

        if ($match->found() && ($page !== null || ($offered && $this->prefersMarkdown($request)))) {
            return $this->markdown($match, $headers);
        }

        return response($this->renderer->html($match, sent: $request->query('sent') === '1'), $match->found() ? 200 : 404, $headers);
    }

    /**
     * Moved for good, so a search engine updates its list, though a browser
     * asks again each time and a mistake can be corrected. The visitor's
     * query goes along unless the new address has one of its own.
     *
     * @param  array<string, string>  $headers
     */
    private function movedTo(Request $request, string $address, array $headers): Response
    {
        $query = $request->getQueryString();
        [$address, $fragment] = array_pad(explode('#', $address, 2), 2, null);

        if ($query !== null && ! str_contains($address, '?')) {
            $address .= '?'.$query;
        }

        return response('', 301, [...$headers, 'Location' => $fragment === null ? $address : "{$address}#{$fragment}"]);
    }

    /**
     * The Markdown version of where an old address leads. A line the owner
     * wrote may name another website, a file or a place on a page, which have
     * none, so those are kept as they are.
     */
    private function markdownAt(string $address): string
    {
        $plain = strpbrk($address, '?#') === false && ! str_ends_with($address, '.md');
        $path = $plain ? $this->oldAddresses->ownPath($address) : null;

        if ($path === null || ! $this->router->resolve($path)->found()) {
            return $address;
        }

        return $path === '' ? $this->mainAddress->to('index.md') : $this->mainAddress->markdown(rtrim($address, '/'));
    }

    /**
     * The path of the page whose Markdown version this path names, so
     * "blog/hello" for "blog/hello.md" and "" for "index.md". Null when it
     * names none. No page has a dot in its address.
     */
    private function pageOfMarkdown(string $path): ?string
    {
        if (! str_ends_with($path, '.md') || $path === '.md') {
            return null;
        }

        return $path === 'index.md' ? '' : substr($path, 0, -3);
    }

    /**
     * Whether the reader asks for Markdown ahead of a web page, as some of
     * the tools assistants read pages with do. A browser never does.
     */
    private function prefersMarkdown(Request $request): bool
    {
        $wanted = $request->getAcceptableContentTypes();
        $markdown = array_search('text/markdown', $wanted, true);
        $html = array_search('text/html', $wanted, true);

        return $markdown !== false && ($html === false || $markdown < $html);
    }

    /**
     * It names the page as the original, so a search engine that finds both
     * lists the page.
     *
     * @param  array<string, string>  $headers
     */
    private function markdown(FrontendMatch $match, array $headers): Response
    {
        return response($this->renderer->markdown($match), 200, [
            ...$headers,
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Link' => '<'.$this->renderer->canonical($match).'>; rel="canonical"',
        ]);
    }
}
