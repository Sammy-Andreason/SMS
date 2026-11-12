<?php

declare(strict_types=1);

use App\Platform\Authorization\PermissionRegistry;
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

// Static part only; the dynamic role-by-role walk arrives with the permission registry in Task 8.
it('declares a permission on every school route', function (): void {
    expect(unguardedSchoolRoutes())->toBe([]);
});

it('catches the unguarded fixture route', function (): void {
    Fixtures::enable();

    expect(unguardedSchoolRoutes())->toBe(['/api/v1/schools/{school}/fixture/unguarded declares no `can:` permission']);
});

it('has a role-permission map ready for Task 8', function (): void {
    expect(PermissionRegistry::map())->toBe([]);
});
