<?php

namespace App\Api\Http;

use App\Api\Refusal;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * Every address under /api that no other route answers. Without it a website
 * on the same install would answer with a page.
 */
final class UnknownAddressController
{
    public function __invoke(Request $request, Router $router): never
    {
        $allowed = [];

        /** @var Route $route */
        foreach ($router->getRoutes()->getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), 'api.v1.') && $route->matches($request, includingMethod: false)) {
                $allowed = [...$allowed, ...$route->methods()];
            }
        }

        throw $allowed === [] ? Refusal::addressNotFound() : Refusal::method(array_values(array_unique($allowed)));
    }
}
