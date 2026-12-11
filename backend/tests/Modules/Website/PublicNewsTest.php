<?php

declare(strict_types=1);

use App\Modules\Website\Actions\PublishPost;
use App\Modules\Website\Actions\SavePost;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\Queries\PublicSite;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * News & Updates on the public site (website plan W6, N19): published posts only, of the school the address names,
 * newest first, 10 a page, the kind tabs as links; one article with its Open Graph tags; a draft only in the staff
 * preview. Every page is asked in both address modes.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

/**
 * A published post of $school ($attributes over the factory's), made with no school left set afterwards.
 *
 * @param  array<string, mixed>  $attributes
 */
function publishedPost(School $school, array $attributes = []): WebsitePost
{
    return app(CurrentSchool::class)->run($school, fn (): WebsitePost => WebsitePost::factory()->published()->create($attributes));
}

/** @param  array<string, mixed>  $attributes */
function draftPost(School $school, array $attributes = []): WebsitePost
{
    return app(CurrentSchool::class)->run($school, fn (): WebsitePost => WebsitePost::factory()->create($attributes));
}

/**
 * The titles of the news rows on a page, in order.
 *
 * @return list<string>
 */
function newsTitles(string $html): array
{
    preg_match_all('~<span class="news-title">([^<]*)~', $html, $m);

    return array_map(fn (string $title): string => html_entity_decode(trim($title)), $m[1]);
}

it('lists published posts newest first, 10 a page, and never a draft', function (string $mode): void {
    $a = Website::school('hillview.test');
    $b = Website::school('riverside.test');
    foreach (range(1, 12) as $day) {
        publishedPost($a, ['title' => "Post {$day}", 'shown_on' => sprintf('2026-10-%02d', $day)]);
    }
    // Same day: the one published later comes first.
    publishedPost($a, ['title' => 'Earlier the same day', 'shown_on' => '2026-10-12', 'published_at' => '2026-10-12 08:00:00']);
    draftPost($a, ['title' => 'A draft', 'shown_on' => '2026-12-31']);
    publishedPost($b, ['title' => 'Riverside news', 'shown_on' => '2026-12-30']);

    $first = (string) http()->get(siteUrl($a, $mode, '/news'))->assertOk()->getContent();
    expect(newsTitles($first))->toBe(['Post 12', 'Earlier the same day', 'Post 11', 'Post 10', 'Post 9', 'Post 8', 'Post 7', 'Post 6', 'Post 5', 'Post 4'])
        ->and($first)->not->toContain('A draft', 'Riverside news');

    $second = (string) http()->get(siteUrl($a, $mode, '/news?page=2'))->assertOk()->getContent();
    expect(newsTitles($second))->toBe(['Post 3', 'Post 2', 'Post 1']);

    // A page past the last is the not-found page; a page that is not a number is the first.
    http()->get(siteUrl($a, $mode, '/news?page=3'))->assertNotFound()->assertSee(__('website.public.not_found.title'));
    expect(newsTitles((string) http()->get(siteUrl($a, $mode, '/news?page[]=2&kind[]=news'))->assertOk()->getContent()))->toHaveCount(10);

    // The home page's latest posts read the same way.
    $latest = app(CurrentSchool::class)->run($a, fn () => app(PublicSite::class)->latestPosts(3));
    expect($latest->pluck('title')->all())->toBe(['Post 12', 'Earlier the same day', 'Post 11']);
})->with('site modes');

it('filters by kind with the tabs as links, and marks the current tab', function (string $mode): void {
    $a = Website::school('hillview.test');
    foreach (range(1, 11) as $day) {
        publishedPost($a, ['kind' => 'vacancy', 'title' => "Vacancy {$day}", 'shown_on' => sprintf('2026-10-%02d', $day), 'job_type' => 'Full-time', 'apply_by' => '2026-11-30']);
    }
    publishedPost($a, ['kind' => 'notice', 'title' => 'Exam timetable', 'shown_on' => '2026-10-20']);
    draftPost($a, ['kind' => 'vacancy', 'title' => 'Draft vacancy', 'shown_on' => '2026-10-21']);
    $base = $mode === 'host' ? '' : '/site/'.$a->slug;

    $page = (string) http()->get(siteUrl($a, $mode, '/news?kind=vacancy'))->assertOk()->getContent();

    expect(newsTitles($page))->toHaveCount(10)
        ->and($page)->not->toContain('Exam timetable', 'Draft vacancy')
        ->and($page)->toContain('<small>Full-time · Apply by 30 Nov 2026</small>')
        // The tabs are links; the current one is marked, the others are not.
        ->and($page)->toContain('<a class="tab current" aria-current="page" href="'.$base.'/news?kind=vacancy">'.__('website.public.news.tabs.vacancy').'</a>')
        ->and($page)->toContain('<a class="tab" href="'.$base.'/news">'.__('website.public.news.tabs.all').'</a>')
        ->and($page)->toContain('<a class="tab" href="'.$base.'/news?kind=notice">'.__('website.public.news.tabs.notice').'</a>')
        ->and($page)->not->toContain('data-filter')
        // The pager keeps the kind: Older on the first page, Newer on the second.
        ->and($page)->toContain('<a class="more-link" href="'.$base.'/news?kind=vacancy&amp;page=2">'.__('website.public.news.older').'</a>')
        ->and($page)->not->toContain(__('website.public.news.newer'));

    $second = (string) http()->get(siteUrl($a, $mode, '/news?kind=vacancy&page=2'))->assertOk()->getContent();
    expect(newsTitles($second))->toBe(['Vacancy 1'])
        ->and($second)->toContain('<a class="more-link" href="'.$base.'/news?kind=vacancy">'.__('website.public.news.newer').'</a>')
        ->and($second)->not->toContain(__('website.public.news.older'));

    // An unknown kind is all.
    $all = (string) http()->get(siteUrl($a, $mode, '/news?kind=event'))->assertOk()->getContent();
    expect($all)->toContain('<a class="tab current" aria-current="page" href="'.$base.'/news">')
        ->and(newsTitles($all)[0])->toBe('Exam timetable');

    // main.js no longer filters the list (the tabs are links, N8 change 2).
    expect((string) file_get_contents(public_path('website-assets/js/main.js')))->not->toContain('filter-tabs', 'news-list');
})->with('site modes');

it('answers 404 for a draft post\'s slug and for another school\'s post', function (string $mode): void {
    $a = Website::school('hillview.test');
    $b = Website::school('riverside.test');
    $draft = draftPost($a, ['title' => 'Draft news', 'slug' => 'draft-news']);
    $theirs = publishedPost($b, ['title' => 'Riverside only', 'slug' => 'riverside-only']);
    $same = publishedPost($b, ['title' => 'Riverside sports day', 'slug' => 'sports-day']);
    $ours = publishedPost($a, ['title' => 'Hillview sports day', 'slug' => 'sports-day']);

    http()->get(siteUrl($a, $mode, '/news/draft-news'))->assertNotFound()->assertSee(__('website.public.not_found.title'))->assertDontSee('Draft news');
    http()->get(siteUrl($a, $mode, '/news/riverside-only'))->assertNotFound()->assertDontSee('Riverside only');
    http()->get(siteUrl($a, $mode, '/news/sports-day'))->assertOk()->assertSee('Hillview sports day')->assertDontSee('Riverside sports day');
    http()->get(siteUrl($b, $mode, '/news/sports-day'))->assertOk()->assertSee('Riverside sports day')->assertDontSee('Hillview sports day');

    // Unpublished, a post's address answers 404 again.
    app(CurrentSchool::class)->run($a, function () use ($ours): void {
        $ours->forceFill(['status' => 'draft', 'published_at' => null])->save();
    });
    http()->get(siteUrl($a, $mode, '/news/sports-day'))->assertNotFound();

    expect([$draft->school_id, $theirs->school_id, $same->school_id])->toBe([$a->id, $b->id, $b->id])
        ->and(app(CurrentSchool::class)->run($a, fn () => app(PublicSite::class)->post('draft-news')))->toBeNull()
        ->and(app(CurrentSchool::class)->run($a, fn () => app(PublicSite::class)->latestPosts(5))->all())->toBe([]);
})->with('site modes');

it('shows a draft in the staff preview to website.manage only, with the ribbon and noindex', function (): void {
    $a = Website::school('hillview.test');
    $b = Website::school('riverside.test');
    $draft = draftPost($a, ['title' => 'Draft news', 'body_source' => 'The **draft** words.', 'body_html' => '<p>The <strong>draft</strong> words.</p>']);
    $theirs = draftPost($b, ['title' => 'Riverside draft']);

    http()->actingAs(ActsInSchool::userWithRole($a, Role::Principal));
    http()->get("http://localhost/s/{$a->slug}/website/preview/posts/{$draft->id}")->assertOk()
        ->assertSee('Draft news')
        ->assertSee('<strong>draft</strong>', false)
        ->assertSee(__('website.preview.ribbon'))
        ->assertSee('<meta name="robots" content="noindex">', false);
    // Another school's post is not found through this school's preview.
    http()->get("http://localhost/s/{$a->slug}/website/preview/posts/{$theirs->id}")->assertNotFound();

    http()->actingAs(ActsInSchool::userWithRole($a, Role::Facilitator));
    http()->get("http://localhost/s/{$a->slug}/website/preview/posts/{$draft->id}")->assertForbidden();
});

it('gives an article its title, description and Open Graph tags with its cover', function (string $mode): void {
    $a = Website::school('hillview.test');
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    $post = app(SavePost::class)->handle(null, [
        'kind' => 'news', 'title' => 'Sports Academy wins the meet', 'shown_on' => '2026-05-28',
        'summary' => 'Our team took the overall trophy.', 'body' => 'Twenty-two students went. See the [gallery](/gallery).',
        'job_type' => null, 'apply_by' => null, 'cover' => Website::jpeg(), 'cover_alt' => 'The team', 'remove_cover' => false,
    ]);
    app(PublishPost::class)->handle($post);
    $cover = WebsitePhoto::query()->findOrFail($post->refresh()->cover_photo_id);
    ActsInSchool::none();
    $host = $mode === 'host' ? 'http://hillview.test' : 'http://localhost';
    $url = siteUrl($a, $mode, '/news/'.$post->slug);

    $page = (string) http()->get($url)->assertOk()->getContent();

    expect($page)->toContain('<title>Sports Academy wins the meet | '.e($a->name).'</title>')
        ->and($page)->toContain('<meta name="description" content="Our team took the overall trophy.">')
        ->and($page)->toContain('<meta property="og:title" content="Sports Academy wins the meet">')
        ->and($page)->toContain('<meta property="og:description" content="Our team took the overall trophy.">')
        ->and($page)->toContain('<meta property="og:type" content="article">')
        // In host mode the stored domain over https (WR102), whatever scheme the request used.
        ->and($page)->toContain('<meta property="og:url" content="'.($mode === 'host' ? 'https://hillview.test/news/'.$post->slug : $url).'">')
        ->and($page)->toContain('<meta property="og:image" content="'.$host.'/website-media/schools/'.$a->id.'/website/'.$cover->id.'/1600.jpg">')
        ->and($page)->toContain('<meta name="twitter:card" content="summary_large_image">')
        // The article: its kind, date, cover and words, the link through the safe text in this mode.
        ->and($page)->toContain('<h1>Sports Academy wins the meet</h1>')
        ->and($page)->toContain('<time datetime="2026-05-28">28 May 2026</time>')
        ->and($page)->toContain('/website/'.$cover->id.'/960.jpg')
        ->and($page)->toContain('href="'.($mode === 'host' ? '' : '/site/'.$a->slug).'/gallery"')
        ->and($page)->toContain(e(__('website.public.news.back')));

    // With no cover, no og:image (the home hero's comes with the page text, W9).
    $plain = publishedPost($a, ['title' => 'No cover', 'slug' => 'no-cover', 'summary' => '']);
    $bare = (string) http()->get(siteUrl($a, $mode, '/news/no-cover'))->assertOk()->getContent();
    expect($bare)->not->toContain('og:image')
        ->and($bare)->toContain('<meta property="og:description" content="No cover">')
        ->and($plain->slug)->toBe('no-cover');
})->with('site modes');
