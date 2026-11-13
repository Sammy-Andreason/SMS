<?php

declare(strict_types=1);

use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use Laravel\Sanctum\Sanctum;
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

// Role x route. Support is left out: only a support grant (Task 15) gives it, and no school record can.
dataset('grantable roles', array_combine(
    array_map(fn (Role $role): string => $role->value, ActsInSchool::grantableRoles()),
    array_map(fn (Role $role): array => [$role], ActsInSchool::grantableRoles()),
));

it('allows and denies each role exactly as the role-permission map says', function (Role $role): void {
    Fixtures::enable();
    [$a] = twoSchools();
    Sanctum::actingAs(ActsInSchool::userWithRole($a, $role));
    $registry = app(PermissionRegistry::class);

    $routes = RouteWalker::probeableRoutes();
    // The three fixture routes at least (a broken walker finds none), plus every real school route.
    expect(count($routes))->toBeGreaterThanOrEqual(3);

    $wrong = [];
    foreach ($routes as $route) {
        $method = RouteWalker::method($route);
        $permission = (string) RouteWalker::permissionOf($route);
        $response = http()->json($method, RouteWalker::pathFor($route, $a));
        $status = $response->getStatusCode();

        if ($registry->allows($role, $permission)) {
            if (in_array($status, [401, 403, 404], true)) {
                $wrong[] = "{$method} {$route->uri()} ({$permission}) should allow {$role->value}, answered {$status}";
            }
        } elseif ($status !== 403 || $response->json('code') !== 'school.forbidden') {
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
