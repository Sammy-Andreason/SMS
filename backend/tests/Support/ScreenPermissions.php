<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Ui\Table\RowAction;
use Illuminate\Routing\Route;
use Livewire\Component;
use LogicException;
use ReflectionMethod;

/**
 * The school web's Livewire screens and the permissions that guard them: each screen's route permission, a kit
 * table's row actions, and the roles that hold one permission without another.
 */
final class ScreenPermissions
{
    /**
     * The probeable web school routes that render $component.
     *
     * @param  class-string<Component>  $component
     * @return list<Route>
     */
    public static function routesOf(string $component): array
    {
        return array_values(array_filter(
            RouteWalker::probeableRoutes(),
            fn (Route $route): bool => RouteWalker::isWeb($route) && $route->getAction('livewire_component') === $component,
        ));
    }

    /**
     * The one permission every route of the screen declares.
     *
     * @param  class-string<Component>  $component
     */
    public static function routePermission(string $component): string
    {
        $permissions = array_values(array_unique(array_map(
            fn (Route $route): string => RouteWalker::permissionOf($route) ?? '',
            self::routesOf($component),
        )));

        return count($permissions) === 1 && $permissions[0] !== ''
            ? $permissions[0]
            : throw new LogicException("[{$component}] has no route, or routes with different permissions.");
    }

    /**
     * The screens with a public save(): the forms.
     *
     * @param  list<class-string<Component>>  $components
     * @return list<class-string<Component>>
     */
    public static function forms(array $components): array
    {
        return array_values(array_filter(
            $components,
            fn (string $class): bool => method_exists($class, 'save') && (new ReflectionMethod($class, 'save'))->isPublic() && self::routesOf($class) !== [],
        ));
    }

    /**
     * A kit table's declared row actions. Needs a current school (a screen may read its state to build them).
     *
     * @param  class-string<Component>  $component
     * @return list<RowAction>
     */
    public static function rowActions(string $component): array
    {
        $actions = (new ReflectionMethod($component, 'rowActions'))->invoke(new $component);

        if (! is_array($actions)) {
            throw new LogicException("[{$component}] is not a kit table.");
        }

        return array_values(array_filter($actions, fn (mixed $action): bool => $action instanceof RowAction));
    }

    /**
     * The staff roles granted $has but not $lacks ($has null: any staff role without $lacks).
     *
     * @return list<Role>
     */
    public static function rolesWithout(string $lacks, ?string $has = null): array
    {
        $registry = app(PermissionRegistry::class);

        return array_values(array_filter(
            Role::staff(),
            fn (Role $role): bool => ! $registry->allows($role, $lacks) && ($has === null || $registry->allows($role, $has)),
        ));
    }
}
