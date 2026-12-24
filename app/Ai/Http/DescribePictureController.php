<?php

namespace App\Ai\Http;

use App\Ai\PictureDescriber;
use App\Files\File;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Suggests alternative text for a picture. The file keeps its own until the
 * person saves the suggestion.
 */
class DescribePictureController extends Controller
{
    public function __invoke(string $uuid, PictureDescriber $describer): JsonResponse
    {
        $file = File::query()->where('uuid', strtolower($uuid))->firstOrFail();

        return response()->json(['text' => $describer->describe($file)]);
    }
}
