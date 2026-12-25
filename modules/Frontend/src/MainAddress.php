<?php

namespace Modules\Frontend;

use App\Sites\CurrentSite;
use Illuminate\Http\Request;

/**
 * The one address of each public page, on the site's main domain, whatever
 * domain the visitor came by. Search engines and AI assistants are given
 * these, so a page isn't counted once per domain.
 */
final class MainAddress
{
    public function __construct(private readonly CurrentSite $site) {}

    /**
     * An address of this site, moved to the main domain. A path becomes a
     * full address, and one that leads to another site stays as it is.
     */
    public function of(string $url): string
    {
        $here = $this->request()->getSchemeAndHttpHost();

        return match (true) {
            $url === $here => $this->origin().'/',
            str_starts_with($url, $here.'/') => $this->origin().substr($url, strlen($here)),
            str_starts_with($url, '/') && ! str_starts_with($url, '//') => $this->origin().$url,
            default => $url,
        };
    }

    /**
     * The address of a page by its path on the site, such as "blog/hello".
     */
    public function to(string $path = ''): string
    {
        return $this->of(rtrim(url('/'), '/').'/'.ltrim($path, '/'));
    }

    /**
     * Where the page at this address of ours is found as Markdown. A query,
     * such as a later page of a list, stays at the end.
     */
    public function markdown(string $page): string
    {
        [$page, $query] = array_pad(explode('?', $this->of($page), 2), 2, null);
        $markdown = $page === $this->to() ? $this->to('index.md') : $page.'.md';

        return $query === null ? $markdown : "{$markdown}?{$query}";
    }

    private function origin(): string
    {
        $request = $this->request();
        $main = $this->site->get()->mainDomain();

        if ($main === null) {
            return $request->getSchemeAndHttpHost();
        }

        $app = parse_url(config()->string('app.url'));
        $app = is_array($app) && ($app['host'] ?? null) === $main ? $app : [];

        // A page answers over http and https, and its address should not
        // depend on which one was asked for.
        $scheme = $request->isSecure() || ($app['scheme'] ?? '') === 'https' ? 'https' : 'http';
        $port = $app === [] ? $request->getPort() : ($app['port'] ?? null);
        $standard = $port === null || in_array((int) $port, [80, 443], true);

        return $scheme.'://'.$main.($standard ? '' : ':'.$port);
    }

    private function request(): Request
    {
        // Asked for each time, since this object can outlive a request.
        return request();
    }
}
