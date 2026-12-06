<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Authorization\AccessContext;
use App\Platform\Settings\SchoolModules;
use Illuminate\Routing\Router;

/**
 * Whether the signed-in viewer may open a named route: holds every `can:` permission it carries. A route that does not
 * exist, or carries no `can:` at all (a page guarded only inside its component), is never offered (phase L review I6).
 * For links one module offers to another's screen through a Platform registry (SourceLinks, SettingsLinks).
 */
final readonly class RouteAccess
{
    public function __construct(private Router $router, private SchoolModules $modules) {}

    /**
     * Whether the viewer may open $route as a page of module $moduleKey's own: the route's name starts with the module's
     * key and a dot, the module is on in the current school, and mayOpen() holds. The one rule for the Platform
     * registries that link one module's page from another's screen (SourceLinks, SettingsLinks, ApprovalQueues); fails
     * closed.
     */
    public function mayOpenOf(string $moduleKey, string $route): bool
    {
        return str_starts_with($route, $moduleKey.'.') && $this->modules->isOn($moduleKey) && $this->mayOpen($route);
    }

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
