<?php

namespace App\Files\Http;

use App\Files\File;
use App\Files\FileServer;
use App\Files\PictureSizes;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ServeFileController extends Controller
{
    /**
     * The name segment is only for readable URLs and is ignored; the uuid
     * alone picks the file, within the current site, and never a trashed one.
     * `?width=` asks for a smaller copy and takes only the fixed widths, since
     * any other would let a visitor make copies without end.
     */
    public function __invoke(Request $request, FileServer $server, PictureSizes $sizes, string $uuid): BinaryFileResponse
    {
        $asked = $request->query('width');
        $width = null;

        if ($asked !== null) {
            $width = (int) array_search($asked, array_combine(PictureSizes::WIDTHS, array_map('strval', PictureSizes::WIDTHS)), true);
            abort_if($width === 0, 404);
        }

        $file = File::query()->where('uuid', strtolower($uuid))->first();

        abort_if($file === null || ! $server->canServe($file, $request), 404);

        $copy = $width === null ? null : $sizes->path($file, $width);

        return $server->respond($file, $request, $copy, $width);
    }
}
