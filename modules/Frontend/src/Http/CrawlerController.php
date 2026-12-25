<?php

namespace Modules\Frontend\Http;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\LlmsText;
use Modules\Frontend\MainAddress;
use Modules\Frontend\Sitemap;

/**
 * The files that programs look for at a fixed address, to learn what a site
 * holds.
 */
class CrawlerController extends Controller
{
    public function __construct(private readonly FrontendSettings $settings) {}

    public function llms(LlmsText $text): Response
    {
        abort_unless($this->settings->offersMarkdown(), 404);

        return $this->file($text->write(), 'text/plain');
    }

    /**
     * Everything may be read, on a site kept out of search too. A search
     * engine has to read a page to learn that it shouldn't list it.
     */
    public function robots(MainAddress $address): Response
    {
        $sitemap = $this->settings->inSearch() ? "\nSitemap: {$address->to('sitemap.xml')}\n" : '';

        return $this->file("User-agent: *\nDisallow:\n".$sitemap, 'text/plain');
    }

    public function sitemap(Sitemap $sitemap): Response
    {
        abort_unless($this->settings->inSearch(), 404);

        // Most hosts send the answer before this starts.
        defer(fn () => $sitemap->divide());

        return $this->file($sitemap->index(), 'application/xml');
    }

    public function sitemapFile(Sitemap $sitemap, string $name): Response
    {
        $file = $this->settings->inSearch() ? $sitemap->file($name) : null;

        return $this->file($file ?? abort(404), 'application/xml');
    }

    private function file(string $body, string $type): Response
    {
        return response($body, 200, [
            'Content-Type' => $type.'; charset=UTF-8',
            'Cache-Control' => 'public, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
