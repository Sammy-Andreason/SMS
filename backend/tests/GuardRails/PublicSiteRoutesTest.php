<?php

declare(strict_types=1);

use App\Modules\Website\Queries\PublicSite;
use App\Platform\Modules\ModuleList;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\Support\ArchitectureRules;
use Tests\Support\SourceFile;

/*
 * The public website's routes (plan W2, N3, N9): every page a visitor can open sets its school through school.public
 * and checks the website is on through module:website, signs nobody in, and reads only through PublicSite.
 */

/** The middleware that sets the school of a public website request (SetPublicSchool). */
const PUBLIC_SCHOOL_MIDDLEWARE = 'school.public';

/** The route parameters that carry a public website's address: the school's domain, or its slug under /site. */
const PUBLIC_ADDRESS_PARAMETERS = ['site', 'websiteHost'];

/** @return list<string> */
function middlewareOf(Route $route): array
{
    return array_values(array_filter($route->gatherMiddleware(), is_string(...)));
}

/** @return list<Route> */
function publicSiteRoutes(): array
{
    return array_values(array_filter(
        RouteFacade::getRoutes()->getRoutes(),
        fn (Route $route): bool => in_array(PUBLIC_SCHOOL_MIDDLEWARE, middlewareOf($route), true),
    ));
}

function describeRoute(Route $route): string
{
    return ($route->getDomain() !== null ? $route->getDomain().' ' : '').'/'.ltrim($route->uri(), '/');
}

/**
 * What is wrong with the public website's routes, as messages: a route with school.public that skips
 * module:website, and a route with a site address (`{site}` or `{websiteHost}`) that skips school.public.
 *
 * @return list<string>
 */
function publicSiteAddressProblems(): array
{
    $problems = [];

    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        $middleware = middlewareOf($route);
        $public = in_array(PUBLIC_SCHOOL_MIDDLEWARE, $middleware, true);

        if ($public && ! in_array('module:website', $middleware, true)) {
            $problems[] = describeRoute($route).' runs school.public without module:website';
        }

        if (! $public && array_intersect(PUBLIC_ADDRESS_PARAMETERS, array_filter($route->parameterNames(), is_string(...))) !== []) {
            $problems[] = describeRoute($route).' takes a site address without school.public';
        }
    }

    sort($problems);

    return $problems;
}

/**
 * Public routes that sign someone in, check a permission or run the staff tenant middleware, or take a method other
 * than GET, or POST behind a throttle (a form).
 *
 * @return list<string>
 */
function publicSiteAccessProblems(): array
{
    $problems = [];

    foreach (publicSiteRoutes() as $route) {
        $middleware = middlewareOf($route);

        foreach ($middleware as $name) {
            if ($name === 'auth' || str_starts_with($name, 'auth:') || str_starts_with($name, 'can:') || $name === 'school.web' || $name === 'school') {
                $problems[] = describeRoute($route)." runs {$name}";
            }
        }

        $methods = array_values(array_diff($route->methods(), ['HEAD']));
        $throttled = array_filter($middleware, fn (string $name): bool => str_starts_with($name, 'throttle:')) !== [];
        if ($methods !== ['GET'] && ! ($methods === ['POST'] && $throttled)) {
            $problems[] = describeRoute($route).' answers '.implode(', ', $methods).($throttled ? '' : ' without a throttle');
        }
    }

    sort($problems);

    return $problems;
}

it('catches a public controller that reads other than through PublicSite (the rule\'s canary)', function (): void {
    // The rule itself runs on the real files in ArchitectureTest.
    expect(ArchitectureRules::publicSiteReads([
        SourceFile::snippet('app/Modules/Website/Http/Public/Leaky.php', 'namespace App\Modules\Website\Http\Public; use App\Modules\Website\Models\WebsitePost; use App\Modules\Website\Actions\SwitchWebsiteOn; use App\Modules\Website\Actions\MarkMessageHandled; use App\Modules\Website\Actions\ReceiveMessage; use App\Modules\Website\Queries\PublicSite; use App\Modules\Website\Site\SiteContext; use Illuminate\Support\Facades\DB; class Leaky { function f(PublicSite $site, SiteContext $c, WebsitePost $typed) { WebsitePost::query()->get(); WebsitePost::findOrFail(1); WebsitePost::whereSlug("x"); return DB::select("select 1"); } }'),
        // Outside Http\Public the rule does not apply (an Action writes through its models).
        SourceFile::snippet('app/Modules/Website/Actions/Fine.php', 'namespace App\Modules\Website\Actions; use App\Modules\Website\Models\WebsitePost; class Fine { function f() { return WebsitePost::query()->get(); } }'),
        // ReceiveMessage, the public forms' write (W11), is the one Action allowed, and only in SiteForms.
        SourceFile::snippet('app/Modules/Website/Http/Public/SiteForms.php', 'namespace App\Modules\Website\Http\Public; use App\Modules\Website\Actions\ReceiveMessage; class SiteForms { function f(ReceiveMessage $receive) {} }'),
    ]))->toBe([
        'app/Modules/Website/Http/Public/Leaky.php:1 uses [App\Modules\Website\Actions\SwitchWebsiteOn]; a public page reads through PublicSite',
        'app/Modules/Website/Http/Public/Leaky.php:1 uses [App\Modules\Website\Actions\MarkMessageHandled]; a public page reads through PublicSite',
        // Any other public controller is refused ReceiveMessage too.
        'app/Modules/Website/Http/Public/Leaky.php:1 uses [App\Modules\Website\Actions\ReceiveMessage]; a public page reads through PublicSite',
        'app/Modules/Website/Http/Public/Leaky.php:1 calls App\Modules\Website\Models\WebsitePost::query(); a public page reads through PublicSite',
        'app/Modules/Website/Http/Public/Leaky.php:1 calls App\Modules\Website\Models\WebsitePost::findOrFail(); a public page reads through PublicSite',
        'app/Modules/Website/Http/Public/Leaky.php:1 calls App\Modules\Website\Models\WebsitePost::whereSlug(); a public page reads through PublicSite',
        'app/Modules/Website/Http/Public/Leaky.php:1 calls Illuminate\Support\Facades\DB::select(); a public page reads through PublicSite',
    ]);
});

it('runs every route that has school.public through module:website, and no route without school.public has the site parameter', function (): void {
    // Both addresses of every public page: the host group and the /site/{site} group (a floor: home and not-found).
    $names = array_map(fn (Route $route): ?string => $route->getName(), publicSiteRoutes());
    expect($names)->toContain('site.host.home', 'site.host.missing', 'site.slug.home', 'site.slug.missing');

    expect(publicSiteAddressProblems())->toBe([]);
});

it('gives no public route auth, can: or school.web, and only GET, or POST with throttle', function (): void {
    expect(publicSiteAccessProblems())->toBe([]);

    // The canary: a public form with no throttle and a page behind a permission.
    RouteFacade::middleware(['web', 'school.public', 'module:website'])->prefix('site/{site}')->group(function (): void {
        RouteFacade::post('/canary-form', fn (): string => '');
        RouteFacade::get('/canary-page', fn (): string => '')->middleware(['auth', 'can:website.manage']);
        RouteFacade::post('/canary-throttled', fn (): string => '')->middleware('throttle:website.forms');
    });

    expect(publicSiteAccessProblems())->toBe([
        '/site/{site}/canary-form answers POST without a throttle',
        '/site/{site}/canary-page runs auth',
        '/site/{site}/canary-page runs can:website.manage',
    ]);
});

it('lets only the Website module own public.php routes', function (): void {
    expect(array_keys(app(ModuleList::class)->routeFiles('public.php')))->toBe(['website']);

    foreach (publicSiteRoutes() as $route) {
        $controller = $route->getControllerClass();
        expect($controller)->not->toBeNull(describeRoute($route).' has a controller')
            ->and(str_starts_with((string) $controller, ArchitectureRules::PUBLIC_SITE_HTTP.'\\'))->toBeTrue(describeRoute($route).' is a public website controller');
    }
});

it('reports a public route that skips school.public (canary)', function (): void {
    $file = SourceFile::root().'/tests/Fixtures/Routes/stray_public.php';
    RouteFacade::middleware('web')->prefix('site/{site}')->name('fixture.slug.')->group($file);
    RouteFacade::middleware('web')->domain('{websiteHost}')->name('fixture.host.')->group($file);
    // school.public without the module's switch.
    RouteFacade::middleware(['web', 'school.public'])->prefix('site/{site}')->get('/unswitched', fn (): string => '');

    expect(publicSiteAddressProblems())->toBe([
        '/site/{site}/stray takes a site address without school.public',
        '/site/{site}/unswitched runs school.public without module:website',
        '{websiteHost} /stray takes a site address without school.public',
    ]);
});

/**
 * The methods of $class with a parameter that could carry a true or false: typed bool, ?bool, true, false or a union
 * holding one, mixed, or untyped (re-review RR-m4: not only a bare `bool`). A true or false default needs one of
 * those types, so it is caught with them.
 *
 * @param  class-string  $class
 * @return list<string>
 */
function boolSwitches(string $class): array
{
    $switches = [];
    foreach ((new ReflectionClass($class))->getMethods() as $method) {
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $names = match (true) {
                $type instanceof ReflectionNamedType => [$type->getName()],
                $type instanceof ReflectionUnionType, $type instanceof ReflectionIntersectionType => array_map(fn (ReflectionType $part): string => (string) $part, $type->getTypes()),
                default => ['mixed'],
            };
            if (array_intersect($names, ['bool', 'true', 'false', 'mixed']) !== []) {
                $switches[] = $method->getName().'($'.$parameter->getName().')';
            }
        }
    }

    return $switches;
}

it('gives PublicSite no switch to read what is not public: none of its methods takes a true or false', function (): void {
    // Review M10: an `onlyPublic: false` on PublicSite would let a public page read a photo with no public copies.
    expect(boolSwitches(PublicSite::class))->toBe([]);

    // The canary: every way a method can take a true or false is caught; a string or a number is not.
    $canary = new class
    {
        /** @param  mixed  $untyped  no native type: the reflection sees none */
        public function a(bool $plain, ?bool $nullable, int|bool $union, false $false, mixed $any, $untyped, int|string $fine, ?string $alsoFine = null, int|string $defaulted = 1): void {}

        public function b(int|string $flag = 0, ?string $text = null, ?bool $last = false): void {}
    };
    expect(boolSwitches($canary::class))->toBe(['a($plain)', 'a($nullable)', 'a($union)', 'a($false)', 'a($any)', 'a($untyped)', 'b($last)']);
});
