<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\PublicAddress;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\RouteCollection;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/*
 * The public website's addresses (plan W2, N3, N9, N26, N27): a school's own domain, or /site/{slug} on a staff host.
 * A visitor sees only the school the host or the slug names, and nothing of the staff side. Made-up domains only.
 */

afterEach(function (): void {
    CurrentSchool::observeForTests(null);
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

it('serves the site of the school whose domain is the request host', function (): void {
    $a = Website::school('hillview.test');

    http()->get('http://hillview.test/')
        ->assertOk()
        ->assertSee($a->name)
        ->assertSee('website-assets/css/styles.css', false)
        ->assertSee('website-assets/js/main.js', false);
});

it('serves the same site under /site/{slug} on the staff host', function (): void {
    $a = Website::school('hillview.test');

    http()->get(siteUrl($a, 'slug', '/'))->assertOk()->assertSee($a->name);
    http()->get("http://localhost/site/{$a->slug}/")->assertOk()->assertSee($a->name);
    // A school with no domain yet is served there too.
    $b = Website::school(null);
    http()->get(siteUrl($b, 'slug', '/'))->assertOk()->assertSee($b->name);
});

it('drops www. from the host', function (): void {
    $a = Website::school('hillview.test');

    http()->get('http://www.hillview.test/')->assertOk()->assertSee($a->name);
    http()->get('http://HillView.TEST/')->assertOk()->assertSee($a->name);
});

it('answers the same 404 to an unknown host, an unknown slug, an inactive school and a school with the website off', function (string $mode): void {
    $inactive = Website::school('closed.test', attributes: ['is_active' => false]);
    $off = Website::school('quiet.test', on: false);
    $unknown = new School(['name' => 'Nobody School', 'slug' => 'no-such-school']);
    $unknown->website_domain = 'nobody.test';

    $bodies = [];
    foreach ([$unknown, $inactive, $off] as $school) {
        $response = http()->get(siteUrl($school, $mode, '/'))->assertNotFound()
            ->assertSee(__('website.public.refused.not_found'))
            ->assertSee('website-assets/css/styles.css', false)
            ->assertDontSee($school->name);
        // Apart from the address itself (its home link, and the asset links on the host asked), the answers are one page.
        $bodies[] = str_replace([(string) $school->website_domain, $school->slug], ['{host}', '{slug}'], (string) $response->getContent());
        // The same for a page under the address, not only its home.
        http()->get(siteUrl($school, $mode, '/news'))->assertNotFound()->assertSee(__('website.public.refused.not_found'));
    }

    expect(array_unique($bodies))->toHaveCount(1)
        ->and(app(CurrentSchool::class)->get())->toBeNull();
})->with('site modes');

it('keeps / redirecting to /schools and /login answering on the staff host', function (): void {
    Website::school('hillview.test');

    http()->get('http://localhost/')->assertRedirect('/schools');
    http()->get('http://localhost/login')->assertOk()->assertDontSee('website-assets/css/styles.css', false);
});

it('serves nothing of the staff side on a school domain', function (): void {
    $a = Website::school('hillview.test');
    $staff = ActsInSchool::userWithRole($a, Role::SchoolAdmin);

    foreach (['/login', '/schools', '/owner', "/s/{$a->slug}", "/s/{$a->slug}/login", '/not-linked'] as $path) {
        http()->get("http://hillview.test{$path}")->assertNotFound()
            ->assertSee(__('website.public.not_found.title'))
            ->assertSee($a->name)
            ->assertSee('website-assets/css/styles.css', false);
    }

    // Signed in on the staff side, a staff member still gets the site there (N3).
    http()->actingAs($staff);
    http()->get("http://hillview.test/s/{$a->slug}")->assertNotFound()->assertSee(__('website.public.not_found.title'));

    // The health check is registered outside routes/web.php, but the site's routes come first, so on the domain it
    // is the site's not-found page too: no health details there (N26). It answers on a staff host.
    http()->get('http://hillview.test/up')->assertNotFound()->assertSee(__('website.public.not_found.title'));
    http()->get('http://localhost/up')->assertOk()->assertDontSee($a->name);
});

it('treats STAFF_HOSTS entries and any IP-literal host as staff hosts', function (): void {
    // phpunit.xml sets STAFF_HOSTS to "staff.example.test, Office.Example.Test" before the application boots.
    $a = Website::school('hillview.test');

    foreach (['http://staff.example.test/', 'http://office.example.test/', 'http://192.168.1.20/', 'http://127.0.0.1/', 'http://[::1]/'] as $url) {
        http()->get($url)->assertRedirect('/schools');
    }

    http()->get('http://192.168.1.20/login')->assertOk()->assertDontSee('website-assets/css/styles.css', false);
    http()->get("http://staff.example.test/site/{$a->slug}")->assertOk()->assertSee($a->name);
});

it('renders the not-found page in the site design with status 404 for an unknown path', function (string $mode): void {
    $a = Website::school('hillview.test');

    foreach (['/no-such-page', '/news/no-such-post/deeper', '/site/'.$a->slug] as $path) {
        $response = http()->get(siteUrl($a, $mode, $path))->assertNotFound()
            ->assertSee(__('website.public.not_found.title'))
            ->assertSee($a->name)
            ->assertSee('class="site-header"', false)
            ->assertSee('class="site-footer"', false);

        // Its link home is the address's own.
        $response->assertSee('href="'.($mode === 'host' ? '/' : "/site/{$a->slug}").'"', false);
    }
})->with('site modes');

it('sets the school for the request and leaves none set afterwards', function (string $mode): void {
    $a = Website::school('hillview.test');
    $set = [];
    CurrentSchool::observeForTests(function (School $school) use (&$set): void {
        $set[] = $school->id;
    });

    // The website's switch is a tenant row: the page answers only because the school's RLS setting is in place.
    http()->get(siteUrl($a, $mode, '/'))->assertOk()->assertSee($a->name);

    expect($set)->toBe([$a->id])
        ->and(app(CurrentSchool::class)->get())->toBeNull()
        ->and(dbSchoolSetting())->toBe('')
        ->and(app()->bound(PublicAddress::class))->toBeFalse();
})->with('site modes');

it('shows school A nothing of school B through either address', function (): void {
    $a = Website::school('hillview.test');
    $b = Website::school('riverside.test');

    // B's slug under A's host is A's not-found page.
    http()->get("http://hillview.test/site/{$b->slug}")->assertNotFound()->assertSee($a->name)->assertDontSee($b->name);
    http()->get("http://hillview.test/site/{$b->slug}/news")->assertNotFound()->assertSee($a->name)->assertDontSee($b->name);

    http()->get('http://hillview.test/')->assertOk()->assertSee($a->name)->assertDontSee($b->name);
    http()->get(siteUrl($a, 'slug', '/'))->assertOk()->assertSee($a->name)->assertDontSee($b->name);
    http()->get('http://riverside.test/')->assertOk()->assertSee($b->name)->assertDontSee($a->name);
    http()->get(siteUrl($b, 'slug', '/'))->assertOk()->assertSee($b->name)->assertDontSee($a->name);
    // B's not-found page under its slug is B's, whatever school a request before it named.
    http()->get(siteUrl($b, 'slug', '/no-such-page'))->assertNotFound()->assertSee($b->name)->assertDontSee($a->name);
});

it('builds links for the mode it is in: root paths on the host, /site/{slug}/ paths otherwise', function (): void {
    $a = Website::school('hillview.test');

    $host = (string) http()->get('http://hillview.test/')->assertOk()->getContent();
    expect($host)->toContain('<a class="brand" href="/">')
        ->and($host)->not->toContain('/site/');

    $slug = (string) http()->get(siteUrl($a, 'slug', '/'))->assertOk()->getContent();
    expect($slug)->toContain('<a class="brand" href="/site/'.$a->slug.'">')
        ->and($slug)->not->toContain('href="/"');

    // After a host request, a slug request still builds its own links (no address carried over).
    http()->get('http://hillview.test/')->assertOk();
    http()->get(siteUrl($a, 'slug', '/no-such-page'))->assertNotFound()->assertSee('href="/site/'.$a->slug.'"', false);
});

it('previews the public pages to holders of website.manage only, with the ribbon and noindex', function (): void {
    $a = Website::school('hillview.test');
    $b = Website::school(null);

    http()->actingAs(ActsInSchool::userWithRole($a, Role::Principal));
    $preview = http()->get("http://localhost/s/{$a->slug}/website/preview")->assertOk()
        ->assertSee(__('website.preview.ribbon'))
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertSee($a->name);
    // Its links go to the public page of the school's domain, which it has.
    expect((string) $preview->getContent())->toContain('<a class="brand" href="http://hillview.test">');

    // Without a domain, the links go to /site/{slug}.
    http()->actingAs(ActsInSchool::userWithRole($b, Role::SchoolAdmin));
    http()->get("http://localhost/s/{$b->slug}/website/preview")->assertOk()->assertSee('<a class="brand" href="/site/'.$b->slug.'">', false);

    // A facilitator may not; a school with the website off has no preview.
    http()->actingAs(ActsInSchool::userWithRole($a, Role::Facilitator));
    http()->get("http://localhost/s/{$a->slug}/website/preview")->assertForbidden();
    $off = Website::school(null, on: false);
    http()->actingAs(ActsInSchool::userWithRole($off, Role::Principal));
    http()->get("http://localhost/s/{$off->slug}/website/preview")->assertNotFound();

    // The public page carries neither.
    http()->get('http://hillview.test/')->assertOk()
        ->assertDontSee(__('website.preview.ribbon'))
        ->assertDontSee('<meta name="robots" content="noindex">', false);
});

it('the layout removes the js class when main.js fails or never finishes', function (): void {
    Website::school('hillview.test');
    $page = (string) http()->get('http://hillview.test/')->assertOk()->getContent();

    // The head script adds `js`, and a 3 second timer takes it away again unless main.js said it finished.
    expect($page)->toMatch('#<script>document\.documentElement\.classList\.add\(\'js\'\);\s*setTimeout\(function \(\) \{ if \(! ?window\.__siteReady\) \{ document\.documentElement\.classList\.remove\(\'js\'\); \} \}, 3000\);</script>#')
        // A main.js that fails to load takes it away at once.
        ->and($page)->toMatch('#<script src="[^"]*website-assets/js/main\.js\?v=[0-9a-f]{12}" onerror="document\.documentElement\.classList\.remove\(\'js\'\)"></script>#');

    // main.js's last line says it finished: a script that throws before it never says so.
    $lines = array_values(array_filter(array_map(trim(...), file(public_path('website-assets/js/main.js')) ?: []), fn (string $line): bool => $line !== ''));
    expect(end($lines))->toBe('window.__siteReady = true;');
});

it('carries the reduced-motion rule and no reveal animation in the stylesheet', function (): void {
    $css = (string) file_get_contents(public_path('website-assets/css/styles.css'));

    expect($css)->toMatch('#@media \(prefers-reduced-motion: reduce\) \{\s*\.js \.reveal \{[^}]*opacity: 1;[^}]*transform: none;[^}]*transition: none;[^}]*\}\s*\}#')
        ->and($css)->not->toContain('@keyframes')
        ->and($css)->not->toMatch('#animation\s*:#');
});

it('answers a request in a method no site page takes with the not-found page, not the framework\'s', function (string $mode): void {
    $a = Website::school('hillview.test');

    // The site's pages answer GET only: a POST to one is refused on the site's own page (phase W1 end, W2-m3), as the
    // site's not-found, status 404 and no Allow header (followups M7).
    http()->post(siteUrl($a, $mode, '/news'))
        ->assertStatus(404)
        ->assertHeaderMissing('Allow')
        ->assertSee(__('website.public.refused.not_found'))
        ->assertSee('website-assets/css/styles.css', false);
})->with('site modes');

it('answers a path with a dot segment on a school domain as the site\'s not-found, with routes cached or not', function (bool $cached): void {
    $a = Website::school('hillview.test');

    // Cached routes (route:cache) refuse a `.` segment in the matcher and fall back to a 405 under HEAD, sent as the
    // site's refusal page; uncached ones reach the site's own not-found page. Both are a 404 in the site's design with
    // no Allow header (followups M7).
    if ($cached) {
        $routes = app('router')->getRoutes();
        if (! $routes instanceof RouteCollection) {
            throw new LogicException('The tests run on uncached routes.');
        }
        app('router')->setCompiledRoutes($routes->compile());
        expect(app('router')->getRoutes())->toBeInstanceOf(CompiledRouteCollection::class);
    }

    foreach (['http://hillview.test/./login', 'http://hillview.test/news/./x', 'http://localhost/site/'.$a->slug.'/./x'] as $url) {
        http()->get($url)
            ->assertStatus(404)
            ->assertHeaderMissing('Allow')
            ->assertSee('website-assets/css/styles.css', false);
    }
})->with(['uncached' => false, 'cached' => true]);

it('links the site\'s stylesheet and script with a version taken from their content, on pages and refusals', function (string $mode): void {
    $a = Website::school('hillview.test');
    $version = fn (string $path): string => substr((string) hash_file('xxh3', public_path('website-assets/'.$path)), 0, 12);

    // A returning visitor's browser fetches a changed stylesheet or script again rather than keeping its old copy
    // (followups M9): the version changes with the file's content.
    $css = 'website-assets/css/styles.css?v='.$version('css/styles.css').'">';
    $js = 'website-assets/js/main.js?v='.$version('js/main.js').'"';
    http()->get(siteUrl($a, $mode, '/'))->assertOk()->assertSee($css, false)->assertSee($js, false);
    // The refusal page (a POST to a page), standalone, links the stylesheet the same way.
    http()->post(siteUrl($a, $mode, '/news'))->assertNotFound()
        ->assertSee(__('website.public.refused.not_found'))
        ->assertSee($css, false);
})->with('site modes');
