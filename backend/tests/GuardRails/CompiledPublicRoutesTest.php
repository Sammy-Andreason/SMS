<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * The public website's host pattern under compiled routes (W2 review, Critical 1). `php artisan route:cache` and
 * `optimize` compile the routes into Symfony's CompiledUrlMatcher, which matches the host and the path as one string
 * ("{host}.{path}"), not the host alone as the uncached router does. A staff host must still reach the staff app,
 * /site/{slug} the site, and a school domain only the site, in both forms. The routes are compiled in memory (as
 * route:cache does) and never written to bootstrap/cache.
 */

/** The route each URL (GET, or `POST http://...`) reaches, by name (or METHOD uri), or the refusal's status. */
function reachedBy(RouteCollection|CompiledRouteCollection $routes, string $url): string
{
    [$method, $url] = str_starts_with($url, 'POST ') ? ['POST', substr($url, 5)] : ['GET', $url];

    try {
        $route = $routes->match(Request::create($url, $method));
    } catch (HttpException $e) {
        return (string) $e->getStatusCode();
    }

    // Compiling names every unnamed route `generated::...` (as route:cache does); those are told by their uri.
    $name = $route->getName();

    return $name === null || str_starts_with($name, 'generated::') ? $route->uri() : $name;
}

it('sends staff hosts to the staff app and school domains to their site, with the routes compiled as route:cache does', function (): void {
    $uncached = Route::getRoutes();
    if (! $uncached instanceof RouteCollection) {
        throw new LogicException('The tests run on uncached routes.');
    }
    $compiled = $uncached->compile();
    if (! is_array($compiled['compiled']) || ! is_array($compiled['attributes'])) {
        throw new LogicException('The routes did not compile.');
    }
    $cached = (new CompiledRouteCollection($compiled['compiled'], $compiled['attributes']))->setRouter(app('router'))->setContainer(app());

    // phpunit.xml lists staff.example.test and office.example.test in STAFF_HOSTS; IP literals are staff hosts.
    $staffHosts = ['localhost', '127.0.0.1', 'staff.example.test', 'office.example.test', '192.168.1.20', '10.0.0.1', '[::1]'];
    $expected = [];
    foreach ($staffHosts as $host) {
        $expected["http://{$host}/"] = '/';
        $expected["http://{$host}/login"] = 'login';
        $expected["http://{$host}/schools"] = 'schools';
        $expected["http://{$host}/s/some-school"] = 'school.home';
        $expected["http://{$host}/site/some-school"] = 'site.slug.home';
        $expected["http://{$host}/site/some-school/news"] = 'site.slug.news';
        $expected["http://{$host}/site/some-school/no-such-page"] = 'site.slug.missing';
        // Dotted paths (W12): the staff host's own robots.txt; the site's under /site/{slug} (its controller answers 404).
        $expected["http://{$host}/robots.txt"] = 'robots';
        $expected["http://{$host}/sitemap.xml"] = '404';
        $expected["http://{$host}/site/some-school/robots.txt"] = 'site.slug.robots';
        $expected["http://{$host}/site/some-school/sitemap.xml"] = 'site.slug.sitemap';
    }
    // School domains, lookalikes of staff hosts included, reach only the site.
    foreach (['hillview.test', 'www.hillview.test', 'localhost.evil.test', 'staff.example.test.evil.test', '192.168.1.20.example.test'] as $host) {
        $expected["http://{$host}/"] = 'site.host.home';
        $expected["http://{$host}/login"] = 'site.host.missing';
        $expected["http://{$host}/s/some-school"] = 'site.host.missing';
        $expected["http://{$host}/site/some-school"] = 'site.host.missing';
        $expected["http://{$host}/robots.txt"] = 'site.host.robots';
        $expected["http://{$host}/sitemap.xml"] = 'site.host.sitemap';
    }

    // Edge forms (W2 re-review minor): a port and an uppercase host are still the staff host; a trailing dot makes
    // a host that is not a staff one (the site's, unknown school); a `./` in the path is a path no staff route has.
    $expected['http://localhost:8000/login'] = 'login';
    $expected['http://LOCALHOST/login'] = 'login';
    $expected['http://Staff.Example.Test/site/some-school'] = 'site.slug.home';
    $expected['http://localhost./login'] = 'site.host.missing';
    $expected['http://staff.example.test./'] = 'site.host.home';
    $expected['http://localhost/./login'] = '404';
    $expected['http://hillview.test/./login'] = 'site.host.missing';
    // The dotted forms probed by hand at the Symfony 8.2.1 upgrade (followups M5): `..`, an encoded `.`, a POST,
    // under /site/{slug}, and a staff page. Each is a refusal or the site's catch-all, never a staff route.
    $expected['http://localhost/../login'] = '404';
    $expected['http://localhost/%2e/login'] = '404';
    $expected['POST http://localhost/./login'] = '404';
    $expected['http://localhost/site/x/./foo'] = 'site.slug.missing';
    $expected['http://localhost/./schools'] = '404';
    $expected['http://hillview.test/../login'] = 'site.host.missing';
    $expected['http://hillview.test/%2e/login'] = 'site.host.missing';
    $expected['POST http://hillview.test/./login'] = '405';
    $expected['http://hillview.test/site/x/./foo'] = 'site.host.missing';
    $expected['http://hillview.test/./schools'] = 'site.host.missing';

    // Symfony routing 8.2.1's compiled matcher refuses any path with a `.` or `..` segment (an encoded one included;
    // browsers resolve them before sending), so the cached form never binds a route for one. Laravel then tries the
    // other verbs with its own matcher, finds the site's catch-all under HEAD, and the router throws 405 (Allow: HEAD).
    // On a site request WebsiteServiceProvider sends that as the site's not-found page, status 404 and no Allow header
    // (followups M7, WR109), as the uncached catch-all does. No route runs, the staff /login least of all.
    $expectedCached = array_replace($expected, [
        'http://hillview.test/./login' => '405',
        'http://hillview.test/../login' => '405',
        'http://hillview.test/%2e/login' => '405',
        'http://hillview.test/site/x/./foo' => '405',
        'http://hillview.test/./schools' => '405',
        'http://localhost/site/x/./foo' => '405',
    ]);

    foreach (['uncached' => [$uncached, $expected], 'cached' => [$cached, $expectedCached]] as $form => [$routes, $wanted]) {
        $reached = [];
        foreach (array_keys($wanted) as $url) {
            $reached[$url] = reachedBy($routes, $url);
        }

        expect($reached)->toBe($wanted, "with {$form} routes");
    }

    // Nothing was written: the cached form exists in memory only.
    expect(app()->routesAreCached())->toBeFalse()
        ->and(is_file(app()->getCachedRoutesPath()))->toBeFalse();
});
