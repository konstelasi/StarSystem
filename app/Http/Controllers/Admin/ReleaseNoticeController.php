<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Update\ReleaseFeed;
use App\Update\Updater;
use Illuminate\Http\JsonResponse;

/**
 * Whether a newer release is out, for the banner. The page asks for this
 * after it has loaded, so a slow or unreachable feed never holds a page up.
 * The feed's own cache keeps it to one check every 12 hours.
 */
class ReleaseNoticeController extends Controller
{
    public function __invoke(ReleaseFeed $feed, Updater $updater): JsonResponse
    {
        $release = $feed->latest()['release'];

        return response()->json([
            'version' => $release?->newerThan($updater->currentVersion()) ? $release->version : null,
        ]);
    }
}
