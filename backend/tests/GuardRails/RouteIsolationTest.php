<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use Illuminate\Routing\Route;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;
use Tests\Support\RouteWalker;

/**
 * @return list<string>
 */
function routesWithoutTenantMiddleware(): array
{
    $problems = [];

    foreach (RouteWalker::schoolRoutes() as $route) {
        if (! RouteWalker::runsTenantMiddleware($route)) {
            $problems[] = '/'.$route->uri().' runs no tenant middleware ('.implode(', ', RouteWalker::TENANT_MIDDLEWARE).')';
        }
    }

    sort($problems);

    return $problems;
}

/** @return list<string> */
function probedUris(): array
{
    $uris = array_map(fn (Route $route): string => RouteWalker::method($route).' '.$route->uri(), RouteWalker::probeableRoutes());
    sort($uris);

    return $uris;
}

/** The fixture routes the dynamic walks must reach; if the walker breaks, this list does not match. */
const PROBED_FIXTURE_ROUTES = [
    'GET api/v1/schools/{school}/fixture/things',
    'GET api/v1/schools/{school}/fixture/things/{thing}',
    'POST api/v1/schools/{school}/fixture/things',
];

it('puts every school route under the API or web school prefix', function (): void {
    $strays = array_values(array_filter(
        array_map(fn ($route): string => $route->uri(), RouteWalker::schoolRoutes()),
        fn (string $uri): bool => ! str_starts_with($uri, 'api/v1/schools/{school}') && ! str_starts_with($uri, 's/{school}'),
    ));

    expect($strays)->toBe([]);
});

it('finds the fixture routes (the router reports `{school:slug}` as `{school}`) with a school parameter and no others', function (): void {
    Fixtures::enable();

    $uris = array_map(fn ($route): string => $route->uri(), RouteWalker::schoolRoutes());
    sort($uris);

    expect($uris)->toBe([
        'api/v1/schools/{school}/fixture/guarded',
        'api/v1/schools/{school}/fixture/things',
        'api/v1/schools/{school}/fixture/things',
        'api/v1/schools/{school}/fixture/things/{thing}',
        'api/v1/schools/{school}/fixture/unguarded',
        's/{school}/fixture',
    ]);
});

it('runs every school route through a tenant middleware', function (): void {
    expect(routesWithoutTenantMiddleware())->toBe([]);
});

it('catches the fixture routes that skip the tenant middleware', function (): void {
    Fixtures::enable();

    expect(routesWithoutTenantMiddleware())->toBe([
        '/api/v1/schools/{school}/fixture/guarded runs no tenant middleware (school)',
        '/s/{school}/fixture runs no tenant middleware (school)',
    ]);
});

it('answers 403 or 404 to a user of another school', function (): void {
    Fixtures::enable();
    [$a, $b] = twoSchools();
    $insider = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $outsider = ActsInSchool::userWithRole($b, Role::SchoolAdmin);
    expect(probedUris())->toBe(PROBED_FIXTURE_ROUTES);

    $leaks = [];
    foreach (RouteWalker::probeableRoutes() as $route) {
        $path = RouteWalker::pathFor($route, $a);
        $method = RouteWalker::method($route);

        // Positive control: A's own admin gets past the tenant and permission checks on the same path.
        Sanctum::actingAs($insider);
        $own = http()->json($method, $path)->getStatusCode();
        if (in_array($own, [401, 403, 404], true)) {
            $leaks[] = "{$method} {$path} answered {$own} to its own school's admin";
        }

        Sanctum::actingAs($outsider);
        $other = http()->json($method, $path)->getStatusCode();
        if (! in_array($other, [403, 404], true)) {
            $leaks[] = "{$method} {$path} answered {$other} to another school's admin";
        }
    }

    expect($leaks)->toBe([]);
});

it('answers 404 when a model parameter belongs to another school', function (): void {
    Fixtures::enable();
    [$a, $b] = twoSchools();
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));

    $probed = [];
    $leaks = [];
    foreach (RouteWalker::probeableRoutes() as $route) {
        $models = RouteWalker::modelParameters($route);
        if ($models === []) {
            continue;
        }

        $method = RouteWalker::method($route);
        $theirs = array_map(fn (string $class) => RouteWalker::makeIn($b, $class), $models);
        $probed[] = "{$method} {$route->uri()}";

        // Positive control: A's own record is found under A's prefix.
        $own = http()->json($method, RouteWalker::pathFor($route, $a))->getStatusCode();
        if ($own === 404) {
            $leaks[] = "{$method} {$route->uri()} did not find school A's own record";
        }

        // B's record under A's prefix: not found, as if it did not exist.
        $response = http()->json($method, RouteWalker::pathFor($route, $a, $theirs));
        if ($response->getStatusCode() !== 404 || $response->json('code') !== 'resource.not_found') {
            $leaks[] = "{$method} {$route->uri()} answered {$response->getStatusCode()} for another school's record";
        }
    }

    expect($probed)->toBe(['GET api/v1/schools/{school}/fixture/things/{thing}'])
        ->and($leaks)->toBe([]);
});
