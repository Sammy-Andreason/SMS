<?php

declare(strict_types=1);

use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Modules\ModuleList;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;
use Tests\Support\RouteWalker;

/**
 * @return list<string>
 */
function unguardedSchoolRoutes(): array
{
    $problems = [];

    foreach (RouteWalker::schoolRoutes() as $route) {
        if (! RouteWalker::declaresPermission($route)) {
            $problems[] = '/'.$route->uri().' declares no `can:` permission';
        }
    }

    return $problems;
}

/**
 * @return list<string>
 */
function unknownRoutePermissions(): array
{
    $known = app(PermissionRegistry::class)->permissions();
    $problems = [];

    foreach (RouteWalker::schoolRoutes() as $route) {
        $permission = RouteWalker::permissionOf($route);

        if ($permission !== null && ! array_key_exists($permission, $known)) {
            $problems[] = '/'.$route->uri()." declares [{$permission}], which no manifest registers";
        }
    }

    sort($problems);

    return $problems;
}

it('declares a permission on every school route', function (): void {
    expect(unguardedSchoolRoutes())->toBe([]);
});

it('catches the unguarded fixture route', function (): void {
    Fixtures::enable();

    expect(unguardedSchoolRoutes())->toBe(['/api/v1/schools/{school}/fixture/unguarded declares no `can:` permission']);
});

it('declares only registered permissions', function (): void {
    expect(unknownRoutePermissions())->toBe([]);
});

it('catches a route permission no manifest registers', function (): void {
    Fixtures::enable();

    expect(unknownRoutePermissions())->toBe([
        '/api/v1/schools/{school}/fixture/guarded declares [fixture.view], which no manifest registers',
        '/s/{school}/fixture declares [fixture.view], which no manifest registers',
    ]);
});

it('gives every route of a switchable module the module middleware, except its start route', function (): void {
    expect(RouteWalker::moduleMiddlewareProblems(app(ModuleList::class)->all))->toBe([]);

    // Annex's three routes: annex/things carries module:annex, annex/start is its start route (exempt, yet still
    // under `can:`), and annex/stray is the canary that leaves the middleware out.
    Fixtures::enableSwitchableModules();

    expect(RouteWalker::moduleMiddlewareProblems(app(ModuleList::class)->all))
        ->toBe(['/s/{school}/annex/stray is a route of the switchable module [annex] without `module:annex`']);
});

it('runs `can:` before `module:` on every route of a switchable module', function (): void {
    expect(RouteWalker::moduleBeforePermissionProblems())->toBe([]);

    Fixtures::enableSwitchableModules();

    // annex/things runs can: then module:; annex/backwards is the canary.
    expect(RouteWalker::moduleBeforePermissionProblems())->toBe(['/s/{school}/annex/backwards runs module:annex before its `can:`']);
});

// Role x route, every role: Support is a platform owner under a real support grant (O11/O14/O18: never wider than the map).
dataset('grantable roles', array_combine(
    array_map(fn (Role $role): string => $role->value, ActsInSchool::testableRoles()),
    array_map(fn (Role $role): array => [$role], ActsInSchool::testableRoles()),
));

it('allows and denies each role exactly as the role-permission map says', function (Role $role): void {
    Fixtures::enable();
    Fixtures::enableSwitchableModules();
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, $role);
    // Every switchable module on in the probed school, so its routes answer by permission, not with their 404.
    RouteWalker::switchModulesOn($a);
    $registry = app(PermissionRegistry::class);

    $routes = RouteWalker::probeableRoutes();
    // The four fixture routes at least (a broken walker finds none), plus every real school route.
    expect(count($routes))->toBeGreaterThanOrEqual(4);

    $wrong = [];
    foreach ($routes as $route) {
        $method = RouteWalker::method($route);
        // Every `can:` of the route: one needing two lets in a holder of both only (since ruling T91 support holds the
        // staff bank form's people.staff.manage, not its people.staff.private).
        $permissions = RouteWalker::permissionsOf($route);
        $permission = implode(' + ', $permissions);
        $response = RouteWalker::callAs($user, $route, RouteWalker::pathFor($route, $a));
        $status = $response->getStatusCode();

        if (array_all($permissions, fn (string $key): bool => $registry->allows($role, $key))) {
            if (in_array($status, [302, 401, 403, 404], true)) {
                $wrong[] = "{$method} {$route->uri()} ({$permission}) should allow {$role->value}, answered {$status}";
            }
        } elseif (! RouteWalker::refusedWith($route, $response, 403)) {
            $wrong[] = "{$method} {$route->uri()} ({$permission}) should deny {$role->value}, answered {$status}";
        }
    }

    expect($wrong)->toBe([]);
})->with('grantable roles');

it('has both allowed and denied cells in the fixture matrix', function (): void {
    Fixtures::enable();
    $registry = app(PermissionRegistry::class);

    expect($registry->allows(Role::SchoolAdmin, 'fixture.things.create'))->toBeTrue()
        ->and($registry->allows(Role::Facilitator, 'fixture.things.view'))->toBeTrue()
        ->and($registry->allows(Role::Facilitator, 'fixture.things.create'))->toBeFalse()
        ->and($registry->allows(Role::Parent, 'fixture.things.view'))->toBeFalse();
});
