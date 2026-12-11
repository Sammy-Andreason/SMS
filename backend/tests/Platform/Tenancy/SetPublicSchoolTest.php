<?php

declare(strict_types=1);

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Settings\Http\RequireModule;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Http\SetPublicSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\PublicAddress;
use App\Platform\Tenancy\PublicHosts;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/*
 * SetPublicSchool (`school.public`, plan W2): the school of a public website request, from the host (a school's
 * website_domain) or the /site/{site} slug, for anonymous visitors. And PublicHosts, which tells a staff host from a
 * school's domain. phpunit.xml lists "staff.example.test, Office.Example.Test" in STAFF_HOSTS.
 */

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * Runs SetPublicSchool on a request for $uri whose route has $parameters, and returns what the next middleware saw.
 *
 * @param  array<mixed>  $parameters  name => value (a dataset's array)
 * @return array<string, mixed>
 */
function throughSetPublicSchool(string $uri, array $parameters): array
{
    $request = Request::create($uri);
    $route = new Route('GET', array_key_exists('site', $parameters) ? 'site/{site}/{path}' : '{path}', fn (): string => '');
    $route->bind($request);
    foreach ($parameters as $name => $value) {
        if (is_string($name) && is_string($value)) {
            $route->setParameter($name, $value);
        }
    }
    $request->setRouteResolver(fn (): Route => $route);

    $seen = [];
    app(SetPublicSchool::class)->handle($request, function (Request $request) use (&$seen, $route): Response {
        $address = app(PublicAddress::class);
        $seen = [
            'school' => app(CurrentSchool::class)->id(),
            'setting' => dbSchoolSetting(),
            'mode' => $address->mode,
            'value' => $address->value,
            'access' => app()->bound(AccessContext::class),
            'parameters' => $route->parameters(),
            'defaults' => array_filter(URL::getDefaultParameters(), fn (mixed $value): bool => $value !== null),
        ];

        return new Response('ok');
    });

    return $seen;
}

it('runs inside the web group, after the session and before route model binding, then module:website', function (): void {
    $school = Website::school('hillview.test');

    foreach (['http://hillview.test/news', "http://localhost/site/{$school->slug}/news"] as $url) {
        $route = RouteFacade::getRoutes()->match(Request::create($url));
        $order = [];
        foreach (app('router')->gatherRouteMiddleware($route) as $middleware) {
            $order[] = is_string($middleware) ? explode(':', $middleware)[0] : 'closure';
        }
        $position = fn (string $class): int => (int) array_search($class, $order, true);

        expect($order)->toContain(StartSession::class, SetPublicSchool::class, SubstituteBindings::class, RequireModule::class)
            ->and($position(StartSession::class))->toBeLessThan($position(SetPublicSchool::class))
            ->and($position(SetPublicSchool::class))->toBeLessThan($position(SubstituteBindings::class))
            ->and($position(SetPublicSchool::class))->toBeLessThan($position(RequireModule::class));
    }
});

it('sets the school from the host, with no user, then forgets the host parameter and fills the URL default', function (): void {
    $school = Website::school('hillview.test');
    // A signed-in staff member is a visitor here: no access is resolved.
    http()->actingAs(ActsInSchool::userWithRole($school, Role::SchoolAdmin));

    $seen = throughSetPublicSchool('http://www.hillview.test/news', ['websiteHost' => 'www.hillview.test', 'path' => 'news']);

    expect($seen)->toBe([
        'school' => $school->id,
        'setting' => $school->id,
        'mode' => 'host',
        'value' => 'www.hillview.test',
        'access' => false,
        'parameters' => ['path' => 'news'],
        'defaults' => ['websiteHost' => 'www.hillview.test'],
    ]);

    app()->terminate();

    expect(app(CurrentSchool::class)->get())->toBeNull()
        ->and(dbSchoolSetting())->toBe('')
        ->and(app()->bound(PublicAddress::class))->toBeFalse()
        ->and(array_filter(URL::getDefaultParameters(), fn (mixed $value): bool => $value !== null))->toBe([]);
});

it('sets the school from the slug, forgets the site parameter and fills the URL default', function (): void {
    $school = Website::school('hillview.test');

    $seen = throughSetPublicSchool("http://localhost/site/{$school->slug}/news", ['site' => $school->slug, 'path' => 'news']);

    expect($seen)->toBe([
        'school' => $school->id,
        'setting' => $school->id,
        'mode' => 'slug',
        'value' => $school->slug,
        'access' => false,
        'parameters' => ['path' => 'news'],
        'defaults' => ['site' => $school->slug],
    ]);

    app()->terminate();
    expect(app(CurrentSchool::class)->get())->toBeNull()->and(dbSchoolSetting())->toBe('');
});

it('answers 404 with no address, an unknown one or an inactive school, and sets nothing', function (array $parameters): void {
    Website::school('closed.test', attributes: ['is_active' => false, 'slug' => 'closed-school']);

    expect(fn () => throughSetPublicSchool('http://example.test/x', $parameters))->toThrow(NotFoundHttpException::class)
        ->and(app(CurrentSchool::class)->get())->toBeNull()
        ->and(dbSchoolSetting())->toBe('')
        ->and(app()->bound(PublicAddress::class))->toBeFalse();
})->with([
    'none' => [['path' => 'x']],
    'unknown host' => [['websiteHost' => 'nobody.test', 'path' => 'x']],
    'unknown slug' => [['site' => 'no-such-school', 'path' => 'x']],
    'inactive by host' => [['websiteHost' => 'closed.test', 'path' => 'x']],
    'inactive by slug' => [['site' => 'closed-school', 'path' => 'x']],
]);

it('tells a staff host from a school domain, the route pattern and the check agreeing on every host', function (): void {
    $staff = ['localhost', 'LOCALHOST', '127.0.0.1', 'staff.example.test', 'office.example.test', 'Office.Example.Test', '192.168.1.20', '10.0.0.1', '[::1]', '[2001:db8::1]'];
    $site = ['hillview.test', 'www.hillview.test', 'staff.example.test.evil.test', 'evil-localhost', 'localhost.evil.test', '192.168.1.20.example.test', 'host_with_underscore.test', 'trailing.dot.test.', 'x'];

    foreach ($staff as $host) {
        expect(PublicHosts::isStaffHost($host))->toBeTrue("{$host} is a staff host")
            ->and(preg_match('{^(?:'.PublicHosts::pattern().')$}i', $host))->toBe(0, "the pattern takes {$host}");
    }
    foreach ($site as $host) {
        expect(PublicHosts::isStaffHost($host))->toBeFalse("{$host} is a site host")
            ->and(preg_match('{^(?:'.PublicHosts::pattern().')$}i', $host))->toBe(1, "the pattern leaves {$host}");
    }

    expect(config('sites.staff_hosts'))->toContain('localhost', '127.0.0.1', 'staff.example.test', 'office.example.test');
});

it('reads a STAFF_HOSTS entry typed with a scheme, a port or a path as its host alone (review M6)', function (): void {
    $before = [$_SERVER['STAFF_HOSTS'] ?? null, $_ENV['STAFF_HOSTS'] ?? null];
    $_SERVER['STAFF_HOSTS'] = $_ENV['STAFF_HOSTS'] = ' https://Web.Example.Test/ ,port.example.test:8443, http://both.example.test:8080/login, [::1]:8000,plain.example.test'
        // Re-review RR-m3: no scheme but `//`, a user before the host, a query or a fragment.
        .',//slash.example.test,me@user.example.test,query.example.test?x=1,https://a:b@cred.example.test:9/x?y#z,frag.example.test#top';

    try {
        $config = require config_path('sites.php');
    } finally {
        $_SERVER['STAFF_HOSTS'] = $before[0];
        $_ENV['STAFF_HOSTS'] = $before[1];
    }
    if ($before[0] === null) {
        unset($_SERVER['STAFF_HOSTS']);
    }
    if ($before[1] === null) {
        unset($_ENV['STAFF_HOSTS']);
    }
    $hosts = is_array($config) && is_array($config['staff_hosts'] ?? null) ? array_values(array_filter($config['staff_hosts'], is_string(...))) : [];

    expect($hosts)->toContain('web.example.test', 'port.example.test', 'both.example.test', '[::1]', 'plain.example.test', 'localhost', '127.0.0.1')
        ->toContain('slash.example.test', 'user.example.test', 'query.example.test', 'cred.example.test', 'frag.example.test')
        ->and(array_filter($hosts, fn (string $host): bool => preg_match('~[/?#@]|:\d+$~', $host) === 1))->toBe([]);
});

it('names STAFF_HOSTS and WEBSITE_DISK in .env.example (review M6)', function (): void {
    $example = (string) file_get_contents(base_path('.env.example'));

    expect($example)->toMatch('~^STAFF_HOSTS=~m')->toMatch('~^WEBSITE_DISK=website$~m');
});

it('knows a site request by its host or a path under site/, with no route matched', function (): void {
    expect(PublicHosts::isSiteRequest(Request::create('http://hillview.test/anything')))->toBeTrue()
        ->and(PublicHosts::isSiteRequest(Request::create('http://localhost/site/x')))->toBeTrue()
        ->and(PublicHosts::isSiteRequest(Request::create('http://localhost/site/x/news')))->toBeTrue()
        ->and(PublicHosts::isSiteRequest(Request::create('http://localhost/sites')))->toBeFalse()
        ->and(PublicHosts::isSiteRequest(Request::create('http://localhost/login')))->toBeFalse()
        ->and(PublicHosts::isSiteRequest(Request::create('http://192.168.1.20/s/x')))->toBeFalse();
});

it('finds an active school by its domain, lowercase and without www., in one query', function (): void {
    $school = Website::school('hillview.test');
    Website::school('closed.test', attributes: ['is_active' => false]);

    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(PublicHosts::schoolFor('WWW.HillView.test')?->id)->toBe($school->id);
    expect(DB::getQueryLog())->toHaveCount(1);

    expect(PublicHosts::schoolFor('hillview.test')?->id)->toBe($school->id)
        ->and(PublicHosts::schoolFor('closed.test'))->toBeNull()
        ->and(PublicHosts::schoolFor('nobody.test'))->toBeNull()
        ->and(PublicHosts::schoolFor('www.'))->toBeNull()
        ->and(School::query()->whereKey($school->id)->value('website_domain'))->toBe('hillview.test');
});
