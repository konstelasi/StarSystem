<?php

namespace App\Http\Middleware;

use App\Models\SchemaModel;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A model being deleted has no entry pages: StarDust is already removing what
 * they would read, so they answer 404. Runs after the route binding.
 */
class RefuseDeletingModel
{
    public function handle(Request $request, Closure $next): Response
    {
        $model = $request->route('model');

        abort_if($model instanceof SchemaModel && $model->isDeleting(), 404);

        return $next($request);
    }
}
