<?php

declare(strict_types=1);

use App\Modules\Website\Actions\PublishPage;
use App\Modules\Website\Actions\SavePageDraft;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PageKey;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\Models\School;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * Sharing and search (website plan W12, N30): the sitemap and robots.txt on the school's own domain (never under
 * /site/{slug}, where the same pages answer on the staff host), the staff host's robots.txt that keeps search engines
 * out, noindex on every slug-mode page and a canonical link on every host-mode page.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

/** A school on hillview.test with the website on and a principal of it signed in. */
function sitemapSchool(): School
{
    $school = Website::school('hillview.test');
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    return $school;
}

it('lists the pages, published posts and published events, and no draft, on the school\'s domain', function (): void {
    $school = sitemapSchool();
    $about = WebsitePage::factory()->create(['key' => PageKey::About]);
    app(SavePageDraft::class)->handle($about, ['head' => ['title' => 'About us']]);
    app(PublishPage::class)->handle($about->refresh());
    $post = WebsitePost::factory()->published()->create(['slug' => 'library-opens']);
    WebsitePost::factory()->create(['slug' => 'draft-post']);
    $event = WebsiteEvent::factory()->published()->create(['slug' => 'sports-day']);
    WebsiteEvent::factory()->create(['slug' => 'draft-event']);
    $dates = [
        'about' => $about->refresh()->published_at?->utc()->toAtomString(),
        'post' => $post->refresh()->updated_at?->utc()->toAtomString(),
        'event' => $event->refresh()->updated_at?->utc()->toAtomString(),
    ];
    // Another school's published post is never listed.
    $other = Website::school('riverside.test');
    ActsInSchool::as($other);
    WebsitePost::factory()->published()->create(['slug' => 'riverside-news']);
    ActsInSchool::none();

    $response = http()->get('http://hillview.test/sitemap.xml')->assertOk();
    expect($response->headers->get('Content-Type'))->toStartWith('application/xml');
    $xml = (string) $response->getContent();
    $sitemap = simplexml_load_string($xml);
    expect($sitemap)->not->toBeFalse();

    $locs = [];
    foreach ($sitemap->url ?? [] as $url) {
        $locs[(string) $url->loc] = (string) $url->lastmod;
    }

    expect(array_keys($locs))->toBe([
        'https://hillview.test',
        'https://hillview.test/about',
        'https://hillview.test/academics',
        'https://hillview.test/admissions',
        'https://hillview.test/events',
        'https://hillview.test/news',
        'https://hillview.test/gallery',
        'https://hillview.test/contact',
        'https://hillview.test/news/library-opens',
        'https://hillview.test/events/sports-day',
    ])
        ->and($dates)->not->toContain(null)
        ->and($locs['https://hillview.test/about'])->toBe($dates['about'])
        ->and($locs['https://hillview.test/news/library-opens'])->toBe($dates['post'])
        ->and($locs['https://hillview.test/events/sports-day'])->toBe($dates['event'])
        // A page never published has no date to give.
        ->and($locs['https://hillview.test/academics'])->toBe('');
    expect($xml)->toStartWith('<?xml version="1.0" encoding="UTF-8"?>')
        ->and($xml)->toContain('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">')
        ->and($xml)->not->toContain('draft-post')
        ->and($xml)->not->toContain('draft-event')
        ->and($xml)->not->toContain('riverside');

    $robots = http()->get('http://hillview.test/robots.txt')->assertOk();
    expect($robots->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and((string) $robots->getContent())->toBe("User-agent: *\nAllow: /\n\nSitemap: https://hillview.test/sitemap.xml\n");
});

it('answers /sitemap.xml and /robots.txt with the not-found page under /site/{slug}', function (): void {
    $school = sitemapSchool();
    WebsitePost::factory()->published()->create(['slug' => 'library-opens']);
    ActsInSchool::none();

    foreach (['/sitemap.xml', '/robots.txt'] as $path) {
        http()->get(siteUrl($school, 'slug', $path))->assertNotFound()
            ->assertSee(__('website.public.not_found.title'))
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertDontSee('library-opens');
    }
});

it('leaves no public/robots.txt and answers Disallow: / on the staff host', function (): void {
    expect(file_exists(public_path('robots.txt')))->toBeFalse();

    foreach (['http://localhost/robots.txt', 'http://staff.example.test/robots.txt'] as $url) {
        $response = http()->get($url)->assertOk();
        expect($response->headers->get('Content-Type'))->toStartWith('text/plain')
            ->and((string) $response->getContent())->toBe("User-agent: *\nDisallow: /\n");
    }
    // The staff host has no sitemap.
    http()->get('http://localhost/sitemap.xml')->assertNotFound();
});

it('marks slug-mode pages noindex and gives host-mode pages a canonical link', function (string $mode): void {
    $school = sitemapSchool();
    WebsitePost::factory()->published()->create(['slug' => 'library-opens']);
    ActsInSchool::none();

    foreach (['/' => 'https://hillview.test', '/news' => 'https://hillview.test/news', '/news?kind=news&page=1' => 'https://hillview.test/news', '/news/library-opens' => 'https://hillview.test/news/library-opens', '/about' => 'https://hillview.test/about'] as $path => $canonical) {
        $html = (string) http()->get(siteUrl($school, $mode, $path))->assertOk()->getContent();
        if ($mode === 'slug') {
            expect($html)->toContain('<meta name="robots" content="noindex">')->and($html)->not->toContain('rel="canonical"');
        } else {
            expect($html)->toContain('<link rel="canonical" href="'.$canonical.'">')->and($html)->not->toContain('name="robots"');
        }
    }

    // A not-found page names no canonical address in either mode.
    $missing = (string) http()->get(siteUrl($school, $mode, '/news/no-such-post'))->assertNotFound()->getContent();
    expect($missing)->not->toContain('rel="canonical"');
})->with('site modes');

it('builds the sitemap, robots.txt, canonical and og:url from the stored domain over https, whatever host and scheme the visitor used', function (): void {
    $school = sitemapSchool();
    $post = WebsitePost::factory()->published()->create(['slug' => 'library-opens']);
    ActsInSchool::none();
    expect($school->website_domain)->toBe('hillview.test');

    foreach (['http://www.hillview.test', 'http://WWW.Hillview.Test', 'https://hillview.test'] as $origin) {
        $xml = (string) http()->get($origin.'/sitemap.xml')->assertOk()->getContent();
        expect($xml)->toContain('<loc>https://hillview.test</loc>', '<loc>https://hillview.test/news/library-opens</loc>')
            ->and($xml)->not->toContain('www.', 'http://hillview', 'Hillview.Test');

        expect((string) http()->get($origin.'/robots.txt')->assertOk()->getContent())
            ->toBe("User-agent: *\nAllow: /\n\nSitemap: https://hillview.test/sitemap.xml\n");

        $article = (string) http()->get($origin.'/news/'.$post->slug)->assertOk()->getContent();
        expect($article)->toContain('<link rel="canonical" href="https://hillview.test/news/library-opens">')
            ->and($article)->toContain('<meta property="og:url" content="https://hillview.test/news/library-opens">');

        expect((string) http()->get($origin.'/')->assertOk()->getContent())
            ->toContain('<link rel="canonical" href="https://hillview.test">', '<meta property="og:url" content="https://hillview.test">');
    }
});
