<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * Finds the routes that belong to one school: API `/api/v1/schools/{school}/...` and
 * web `/s/{school:slug}/...`. Both have a `school` parameter.
 */
final class RouteWalker
{
    /**
     * @return list<Route>
     */
    public static function schoolRoutes(): array
    {
        $routes = [];

        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            if (in_array('school', $route->parameterNames(), true)) {
                $routes[] = $route;
            }
        }

        return $routes;
    }

    /** Whether the route declares a permission through a `can:` middleware. */
    public static function declaresPermission(Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:') && strlen($middleware) > 4) {
                return true;
            }
        }

        return false;
    }
}
