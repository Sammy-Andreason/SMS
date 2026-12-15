<?php

declare(strict_types=1);

use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\Fixtures\Http\FixtureThingController;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Support\Fixtures;
use Tests\Support\RouteWalker;
use Tests\Support\ScreenPermissions;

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

/** The fixture routes the dynamic walks must reach; if the walker breaks, these are missing from what it probes. */
const PROBED_FIXTURE_ROUTES = [
    'GET api/v1/schools/{school}/fixture/things',
    'GET api/v1/schools/{school}/fixture/things/{thing}',
    'POST api/v1/schools/{school}/fixture/things',
    'GET s/{school}/fixture/things',
];

/**
 * The real web screens that exist today. A floor, not the full list: the walker must find at least these, so a
 * walker that stopped seeing `/s/{school:slug}` routes (or Livewire page routes) fails here.
 */
const KNOWN_WEB_SCREENS = [
    'GET s/{school}',
];

/** Whether the uri is one of the canary routes Tests\Support\Fixtures registers (their two prefixes, exactly). */
function isFixtureRoute(string $uri): bool
{
    return $uri === 's/{school}/fixture' || str_starts_with($uri, 's/{school}/fixture/') || str_starts_with($uri, 'api/v1/schools/{school}/fixture/');
}

/**
 * Every real (non-fixture) school route as "METHOD uri", worked out from the router alone and not from
 * RouteWalker::probeableRoutes(), so a walker that skips a real route is caught. Empty until the first module
 * adds a school route; from then on each one must be probed with no edit to these tests.
 *
 * @return list<string>
 */
function realSchoolRouteUris(): array
{
    $uris = [];

    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        if (in_array('school', $route->parameterNames(), true) && ! isFixtureRoute($route->uri())) {
            $uris[] = RouteWalker::method($route).' '.$route->uri();
        }
    }

    sort($uris);

    return $uris;
}

it('puts every school route under the API or web school prefix', function (): void {
    $strays = array_values(array_filter(
        array_map(fn ($route): string => $route->uri(), RouteWalker::schoolRoutes()),
        fn (string $uri): bool => ! str_starts_with($uri, 'api/v1/schools/{school}') && ! str_starts_with($uri, 's/{school}'),
    ));

    expect($strays)->toBe([]);
});

it('keeps every route under /s/ a school route, but for the one public sign-in page', function (): void {
    // The school checks find a route by its `school` parameter. A route under s/ named otherwise would skip the
    // tenant middleware check, the permission check and every probe.
    expect(RouteWalker::webRoutesOutsideTheSchoolChecks())->toBe([]);

    $login = RouteFacade::getRoutes()->getByName('school.login');
    expect($login?->uri())->toBe('s/{schoolSlug}/login');
});

it('reports a route under /s/ whose parameter is not `school` (canary)', function (): void {
    Fixtures::enable();

    expect(RouteWalker::webRoutesOutsideTheSchoolChecks())->toBe(['s/{schoolSlug}/fixture/stray']);
});

it('reports a route under /s/ that only borrows the sign-in page\'s name (canary, N3)', function (): void {
    RouteFacade::get('s/{schoolSlug}/borrowed', fn (): string => '')->name('school.login');
    RouteFacade::getRoutes()->refreshNameLookups();

    expect(RouteWalker::webRoutesOutsideTheSchoolChecks())->toBe(['s/{schoolSlug}/borrowed']);
});

it('runs every owner route through auth and owner, with no school, and owner nowhere else', function (): void {
    expect(RouteWalker::ownerRouteProblems())->toBe([]);

    // The owner area exists and is seen (a walker that found no owner route would pass the line above).
    $owner = array_values(array_map(
        fn ($route): string => $route->uri(),
        array_filter(RouteFacade::getRoutes()->getRoutes(), RouteWalker::isOwner(...)),
    ));
    sort($owner);
    expect($owner)->toBe(['owner', 'owner/schools/create']);
});

it('reports an owner route without the owner guard, one with a school, and the guard used elsewhere (canary)', function (): void {
    RouteFacade::get('owner/stray', fn (): string => '')->middleware('auth');
    RouteFacade::get('owner/{school:slug}/peek', fn (): string => '')->middleware(['auth', 'owner']);
    RouteFacade::get('elsewhere', fn (): string => '')->middleware(['auth', 'owner']);
    // Only the prefix itself counts: a route merely starting with the word is not the owner area.
    RouteFacade::get('ownership', fn (): string => '');

    expect(RouteWalker::ownerRouteProblems())->toBe([
        '/elsewhere runs owner outside /owner',
        '/owner/stray does not run auth and owner',
        '/owner/{school}/peek is an owner route with a school',
    ]);
});

it('finds the fixture routes (the router reports `{school:slug}` as `{school}`) with a school parameter', function (): void {
    $before = array_map(fn ($route): string => $route->uri(), RouteWalker::schoolRoutes());
    Fixtures::enable();

    $uris = array_map(fn ($route): string => $route->uri(), RouteWalker::schoolRoutes());
    $fixtures = array_values(array_filter($uris, isFixtureRoute(...)));
    sort($fixtures);

    // Exactly these fixtures (the public fixture route has no school parameter and must be left out) ...
    expect($fixtures)->toBe([
        'api/v1/schools/{school}/fixture/guarded',
        'api/v1/schools/{school}/fixture/things',
        'api/v1/schools/{school}/fixture/things',
        'api/v1/schools/{school}/fixture/things/{thing}',
        'api/v1/schools/{school}/fixture/unguarded',
        's/{school}/fixture',
        's/{school}/fixture/things',
    ]);
    // ... on top of the real school routes, none of which is a fixture.
    expect(array_values(array_diff($uris, $fixtures)))->toBe($before);
});

it('probes every real school route and every fixture route in the dynamic walks', function (): void {
    Fixtures::enable();

    $probed = probedUris();

    foreach ([...PROBED_FIXTURE_ROUTES, ...realSchoolRouteUris()] as $uri) {
        expect($probed)->toContain($uri);
    }
});

it('finds the known web screens among the school routes it probes', function (): void {
    $probed = probedUris();

    foreach (KNOWN_WEB_SCREENS as $uri) {
        expect(realSchoolRouteUris())->toContain($uri)
            ->and($probed)->toContain($uri);
    }
});

it('would notice a real school route the dynamic walks do not reach', function (): void {
    // Canary for the test above: a route on the real prefix that fails the static checks is not probeable.
    RouteFacade::get('api/v1/schools/{school}/canary/unprobed', fn (): string => 'x');
    // Only the two fixture prefixes are fixtures: a real route that merely contains the word still counts.
    RouteFacade::get('api/v1/schools/{school}/fixtures', fn (): string => 'x');
    RouteFacade::get('api/v1/schools/{school}/sports/fixture/list', fn (): string => 'x');
    // A web screen outside the tenant group is a real route the walks cannot probe.
    RouteFacade::get('s/{school:slug}/canary', fn (): string => 'x')->middleware('can:school.structure.view');

    expect(realSchoolRouteUris())->toContain(
        'GET api/v1/schools/{school}/canary/unprobed',
        'GET api/v1/schools/{school}/fixtures',
        'GET api/v1/schools/{school}/sports/fixture/list',
        'GET s/{school}/canary',
    );
    expect(probedUris())->not->toContain('GET api/v1/schools/{school}/canary/unprobed')
        ->and(probedUris())->not->toContain('GET s/{school}/canary');
});

it('binds every other parameter of a school route to a typed model, so the 404 probe cannot be dodged', function (): void {
    Fixtures::enable();

    $untyped = [];
    foreach (RouteWalker::schoolRoutes() as $route) {
        foreach (RouteWalker::untypedParameters($route) as $name) {
            $untyped[] = "/{$route->uri()} takes {{$name}} without a typed model";
        }
    }

    expect($untyped)->toBe([]);
});

it('catches a route parameter that is not a typed model', function (): void {
    $typed = new Route(['GET'], 'api/v1/schools/{school}/fixture/things/{thing}', [FixtureThingController::class, 'show']);
    $string = new Route(['GET'], 'api/v1/schools/{school}/things/{thing}', fn (string $thing): string => $thing);
    $missing = new Route(['GET'], 'api/v1/schools/{school}/things/{thing}/{part}', fn (FixtureParent $thing): string => 'x');

    // A Livewire page route: its parameters are the component's mount(), not Livewire's page controller.
    $component = new class
    {
        public function mount(FixtureParent $thing, string $part): void {}
    };
    $livewire = new Route(['GET'], 's/{school}/things/{thing}/{part}', ['uses' => fn (): string => 'x', 'livewire_component' => $component::class]);
    expect(RouteWalker::modelParameters($livewire))->toBe(['thing' => FixtureParent::class])
        ->and(RouteWalker::untypedParameters($livewire))->toBe(['part']);
    // A form's create route shares the edit route's component: the optional record it never takes from the URL is
    // not one of its parameters (and its edit route still is probed with it).
    $form = new class
    {
        public function mount(?FixtureParent $thing = null): void {}
    };
    $create = new Route(['GET'], 's/{school}/things/create', ['uses' => fn (): string => 'x', 'livewire_component' => $form::class]);
    $edit = new Route(['GET'], 's/{school}/things/{thing}/edit', ['uses' => fn (): string => 'x', 'livewire_component' => $form::class]);
    expect(RouteWalker::modelParameters($create))->toBe([])
        ->and(RouteWalker::modelParameters($edit))->toBe(['thing' => FixtureParent::class]);

    expect(RouteWalker::untypedParameters($typed))->toBe([])
        ->and(RouteWalker::untypedParameters($string))->toBe(['thing'])
        ->and(RouteWalker::untypedParameters($missing))->toBe(['part']);

    [$a] = twoSchools();
    expect(fn () => RouteWalker::pathFor($string, $a))->toThrow(LogicException::class, '{thing}');
});

it('runs every school route through a tenant middleware', function (): void {
    expect(routesWithoutTenantMiddleware())->toBe([]);
});

it('catches the fixture routes that skip the tenant middleware', function (): void {
    Fixtures::enable();

    expect(routesWithoutTenantMiddleware())->toBe([
        '/api/v1/schools/{school}/fixture/guarded runs no tenant middleware (school, school.web)',
        '/s/{school}/fixture runs no tenant middleware (school, school.web)',
    ]);
});

it('answers 403 or 404 to a user of another school', function (): void {
    Fixtures::enable();
    [$a, $b] = twoSchools();
    // Every switchable module on in A, so its routes answer its own user by permission, not with their 404.
    RouteWalker::switchModulesOn($a);
    // Each route as the role that holds its permission (the school admin, or the accountant for Books setup and
    // fees setup), in A and in B.
    $users = [];
    // A permission no built-in role grants (payables.bill.approve_high) is held through a role of the school's own.
    $userFor = function (School $school, Route $route) use (&$users): User {
        $permission = (string) RouteWalker::permissionOf($route);

        return $users[$school->id.ScreenPermissions::holderKey($permission)] ??= ScreenPermissions::holderOf($school, $permission);
    };
    // What is probed is checked by 'probes every real school route and every fixture route'.
    expect(RouteWalker::probeableRoutes())->not->toBeEmpty();

    $leaks = [];
    foreach (RouteWalker::probeableRoutes() as $route) {
        $path = RouteWalker::pathFor($route, $a);
        $method = RouteWalker::method($route);

        // Positive control: A's own admin gets past the tenant and permission checks on the same path. (Each
        // route is called the way its clients call it: a token for the API, a session for the web.)
        $own = RouteWalker::callAs($userFor($a, $route), $route, $path)->getStatusCode();
        if (in_array($own, [302, 401, 403, 404], true)) {
            $leaks[] = "{$method} {$path} answered {$own} to its own school's admin";
        }

        $other = RouteWalker::callAs($userFor($b, $route), $route, $path)->getStatusCode();
        if (! in_array($other, [403, 404], true)) {
            $leaks[] = "{$method} {$path} answered {$other} to another school's admin";
        }
    }

    expect($leaks)->toBe([]);
});

it('answers 404 when a model parameter belongs to another school', function (): void {
    Fixtures::enable();
    [$a, $b] = twoSchools();
    // Every switchable module on in A (its routes would answer 404 for the module, not the record), and each route
    // as the role that holds its permission, so the positive control gets past the permission check.
    RouteWalker::switchModulesOn($a);
    $users = [];
    $userFor = function (Route $route) use (&$users, $a): User {
        $permission = (string) RouteWalker::permissionOf($route);

        return $users[ScreenPermissions::holderKey($permission)] ??= ScreenPermissions::holderOf($a, $permission);
    };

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
        $own = RouteWalker::callAs($userFor($route), $route, RouteWalker::pathFor($route, $a))->getStatusCode();
        if (in_array($own, [403, 404], true)) {
            $leaks[] = "{$method} {$route->uri()} did not let its holder reach school A's own record";
        }

        // B's record under A's prefix: not found, as if it did not exist.
        $response = RouteWalker::callAs($userFor($route), $route, RouteWalker::pathFor($route, $a, $theirs));
        if (! RouteWalker::refusedWith($route, $response, 404)) {
            $leaks[] = "{$method} {$route->uri()} answered {$response->getStatusCode()} for another school's record";
        }
    }

    // The fixture route with a model parameter proves the walk ran; real routes with one are probed too (a fees
    // route among them, behind module:fees and the accountant's permission).
    expect($probed)->toContain('GET api/v1/schools/{school}/fixture/things/{thing}', 'GET s/{school}/fees/heads/{head}/edit')
        ->and($leaks)->toBe([]);
});
