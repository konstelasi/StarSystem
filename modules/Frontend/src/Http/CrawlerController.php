<?php

namespace Modules\Frontend\Http;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\LlmsText;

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

    private function file(string $body, string $type): Response
    {
        return response($body, 200, [
            'Content-Type' => $type.'; charset=UTF-8',
            'Cache-Control' => 'public, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
