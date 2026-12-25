<?php

namespace App\Http\Controllers\Admin;

use App\Help\Guides;
use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Any member may read the guides, since they hold nothing about the site.
 */
class GuideController extends Controller
{
    public function __invoke(Guides $guides, string $name): Response
    {
        $html = $guides->html($name);

        abort_if($html === null, 404);

        return Inertia::render('admin/Guide', ['title' => $guides->title($name), 'html' => $html]);
    }
}
