<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Authorization\AccessContext;
use Illuminate\Routing\Router;

/**
 * Whether the signed-in viewer may open a named route: holds every `can:` permission it carries. A route that does not
 * exist, or carries no `can:` at all (a page guarded only inside its component), is never offered (phase L review I6).
 * For links one module offers to another's screen through a Platform registry (SourceLinks, SettingsLinks).
 */
final readonly class RouteAccess
{
    public function __construct(private Router $router) {}

    public function mayOpen(string $name): bool
    {
        $route = $this->router->getRoutes()->getByName($name);
        $access = AccessContext::current();
        if ($route === null || $access === null) {
            return false;
        }

        $guarded = false;
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:')) {
                if (! $access->can(substr($middleware, 4))) {
                    return false;
                }
                $guarded = true;
            }
        }

        return $guarded;
    }
}
