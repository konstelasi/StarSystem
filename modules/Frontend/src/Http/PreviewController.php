<?php

namespace Modules\Frontend\Http;

use App\Entries\EntryManager;
use App\Http\Controllers\Controller;
use App\Models\SchemaModel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Frontend\DraftPage;
use Modules\Frontend\PageRenderer;

/**
 * A saved entry drawn as a page of the site, under a bar that says it is a
 * preview. A draft is drawn nowhere else, so the route asks for someone who
 * may view the entry and nothing may keep the answer. Beside the entry's form
 * there is no bar, since the form says what the page is.
 */
class PreviewController extends Controller
{
    public function __construct(
        private readonly EntryManager $entries,
        private readonly DraftPage $pages,
        private readonly PageRenderer $renderer,
    ) {}

    public function __invoke(Request $request, SchemaModel $model, int $entry): Response
    {
        $found = $this->entries->get($model, $entry);
        abort_if($found === null || $this->entries->isTrashed($found), 404);

        $match = $this->pages->match($model, $found) ?? abort(404);
        $public = $this->pages->liveAddress($match) !== null;

        // A form on a page visitors can't see would send to nowhere.
        $page = $this->renderer->html($match, closed: ! $public, preview: true);

        if ($request->query('beside') !== '1') {
            $page = $this->underBar($page, $this->bar($public));
        }

        return response($page, 200, [
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'same-origin',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The colours are in the tag itself, so no theme hides the bar by
     * accident.
     */
    private function bar(bool $public): string
    {
        $style = 'display:block;position:relative;z-index:2147483647;margin:0;padding:12px 16px;'
            .'background:#1f2937;color:#ffffff;font:15px/1.5 system-ui,sans-serif;text-align:center';
        $text = $public ? 'This is how the page looks to visitors now.' : 'Visitors can\'t see this page yet.';

        return '<div role="status" style="'.$style.'"><strong>Preview.</strong> '.e($text).'</div>';
    }

    /**
     * The page with the bar as the first thing in its body, or ahead of
     * everything when the theme writes no body tag.
     */
    private function underBar(string $html, string $bar): string
    {
        $found = preg_match('/<body\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>/i', $html, $tag, PREG_OFFSET_CAPTURE) === 1;

        return $found ? substr_replace($html, $bar, $tag[0][1] + strlen($tag[0][0]), 0) : $bar.$html;
    }
}
