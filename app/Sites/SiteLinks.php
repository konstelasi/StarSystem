<?php

namespace App\Sites;

use Illuminate\Support\Facades\URL;

/**
 * Builds links that leave the site, such as those in mail, from the site's
 * own address. The request's Host header is whatever the sender typed, and
 * a password reset link built from it would hand the token to them.
 *
 * While multi-site is off APP_URL wins over the site's domains, because no
 * screen edits those yet and .env is the one place an owner can change the
 * address. With it on, the site's first domain replaces the host.
 */
final class SiteLinks
{
    public function __construct(private readonly CurrentSite $site) {}

    public function root(): string
    {
        $root = rtrim(config()->string('app.url'), '/');

        if (! config('starsystem.multisite') || ! $this->site->has()) {
            return $root;
        }

        $domain = $this->site->get()->domains[0] ?? null;

        if ($domain === null) {
            return $root;
        }

        $parts = parse_url($root);

        return ($parts['scheme'] ?? 'https').'://'.$domain
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '');
    }

    /**
     * Runs $link with every generated address starting at root().
     *
     * @param  callable(): string  $link
     */
    public function make(callable $link): string
    {
        $root = $this->root();

        // The scheme too, or the generator swaps the root's for the request's.
        URL::useOrigin($root);
        URL::forceScheme(parse_url($root, PHP_URL_SCHEME) ?: null);

        try {
            return $link();
        } finally {
            URL::useOrigin(null);
            URL::forceScheme(null);
        }
    }
}
