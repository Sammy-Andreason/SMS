<?php

declare(strict_types=1);

use Tests\Support\Fixtures;
use Tests\Support\RouteWalker;

// The dynamic probes (call as a user of another school, pass another school's ids) need users
// with school membership and arrive with Task 8. Until then this suite proves the walker finds
// the routes it will probe.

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
        'api/v1/schools/{school}/fixture/unguarded',
        's/{school}/fixture',
    ]);
});
