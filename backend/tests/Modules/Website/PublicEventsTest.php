<?php

declare(strict_types=1);

use App\Modules\Website\Actions\PublishEvent;
use App\Modules\Website\Actions\SaveEventWriteUp;
use App\Modules\Website\Actions\SetCoverPhoto;
use App\Modules\Website\Actions\UnpublishEvent;
use App\Modules\Website\Actions\UploadPhotos;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Queries\PublicSite;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * Events on the public site (website plan W7, N17): the calendar shell (hidden until main.js shows it) and the list of
 * upcoming events, the past events with their write-ups and photos, and one page per event with its Open Graph tags.
 * Published events of the school the address names only; "upcoming" is by the school's own day, never UTC's. Every
 * page is asked in both address modes.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

/** @param  array<string, mixed>  $attributes */
function publishedEvent(School $school, array $attributes = []): WebsiteEvent
{
    return app(CurrentSchool::class)->run($school, fn (): WebsiteEvent => WebsiteEvent::factory()->published()->create($attributes));
}

/** @param  array<string, mixed>  $attributes */
function draftEvent(School $school, array $attributes = []): WebsiteEvent
{
    return app(CurrentSchool::class)->run($school, fn (): WebsiteEvent => WebsiteEvent::factory()->create($attributes));
}

/**
 * $count photos uploaded to $event by a principal of $school, then published with it when $publish (none left signed in).
 *
 * @return list<WebsitePhoto>
 */
function photosOfEvent(School $school, WebsiteEvent $event, int $count, bool $publish = true): array
{
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    $photos = app(UploadPhotos::class)->handle(array_map(fn (int $n): mixed => Website::jpeg("photo-{$n}.jpg"), range(1, $count)), null, $event, '');
    if ($publish) {
        app(PublishEvent::class)->handle($event);
    }
    $photos = array_map(fn (WebsitePhoto $photo): WebsitePhoto => $photo->refresh(), $photos);
    ActsInSchool::none();

    return $photos;
}

/**
 * The titles of the upcoming rows on a page, in order.
 *
 * @return list<string>
 */
function upcomingTitles(string $html): array
{
    preg_match_all('~<li class="event-row"[^>]*>.*?<strong>(?:<a [^>]*>)?([^<]*)~s', $html, $m);

    return array_map(fn (string $title): string => html_entity_decode(trim($title)), $m[1]);
}

/**
 * The titles of the past events on a page, in order.
 *
 * @return list<string>
 */
function pastTitles(string $html): array
{
    preg_match_all('~<article class="past-event"[^>]*>.*?<h3>(?:<a [^>]*>)?([^<]*)~s', $html, $m);

    return array_map(fn (string $title): string => html_entity_decode(trim($title)), $m[1]);
}

it('lists an event under upcoming until its last day has passed in the school\'s time zone', function (string $mode): void {
    $a = Website::school('hillview.test');
    expect($a->timezone)->toBe('Asia/Thimphu');
    publishedEvent($a, ['title' => 'One day', 'starts_on' => '2027-03-10']);
    publishedEvent($a, ['title' => 'Three days', 'starts_on' => '2027-03-08', 'ends_on' => '2027-03-10']);
    publishedEvent($a, ['title' => 'Next week', 'starts_on' => '2027-03-17']);
    publishedEvent($a, ['title' => 'Last month', 'starts_on' => '2027-02-10']);

    // 23:30 in Thimphu on the last day (17:30 UTC): still upcoming, the earliest start first.
    http()->travelTo(CarbonImmutable::parse('2027-03-10 23:30', 'Asia/Thimphu'));
    $page = (string) http()->get(siteUrl($a, $mode, '/events'))->assertOk()->getContent();
    expect(upcomingTitles($page))->toBe(['Three days', 'One day', 'Next week'])
        ->and(pastTitles($page))->toBe(['Last month']);

    // 00:30 the next day in Thimphu, still 10 March in UTC (18:30): both are past now, the latest last day first (on
    // the same last day, the later start).
    http()->travelTo(CarbonImmutable::parse('2027-03-11 00:30', 'Asia/Thimphu'));
    expect(CarbonImmutable::now('UTC')->isSameDay(CarbonImmutable::parse('2027-03-10 12:00', 'UTC')))->toBeTrue();
    $page = (string) http()->get(siteUrl($a, $mode, '/events'))->assertOk()->getContent();
    expect(upcomingTitles($page))->toBe(['Next week'])
        ->and(pastTitles($page))->toBe(['One day', 'Three days', 'Last month']);

    // The home page's upcoming column reads the same way, with its limit.
    $upcoming = app(CurrentSchool::class)->run($a, fn () => app(PublicSite::class)->upcomingEvents(1));
    expect($upcoming->pluck('title')->all())->toBe(['Next week']);
})->with('site modes');

it('shows a past event with its write-up and photos in the demo\'s album markup, cover first', function (string $mode): void {
    $a = Website::school('hillview.test');
    http()->travelTo(CarbonImmutable::parse('2027-03-20 12:00', 'Asia/Thimphu'));
    $event = draftEvent($a, ['title' => 'Science fair', 'starts_on' => '2027-03-10', 'type' => 'academic', 'note' => 'The short note.']);
    [$first, $second, $third] = photosOfEvent($a, $event, 3);
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    app(SetCoverPhoto::class)->handle($second);
    app(SaveEventWriteUp::class)->handle($event, 'Students showed **their own** experiments.');
    ActsInSchool::none();
    $base = $mode === 'host' ? 'http://hillview.test' : 'http://localhost';
    $copy = fn (WebsitePhoto $photo, int $width): string => "{$base}/website-media/schools/{$a->id}/website/{$photo->id}/{$width}.jpg";

    $page = (string) http()->get(siteUrl($a, $mode, '/events'))->assertOk()->getContent();

    expect($page)->toContain('<section class="section section--tint" id="past-events">')
        ->and($page)->toContain('<article class="past-event" data-date="2027-03-10" data-type="academic">')
        ->and($page)->toContain('<p class="past-meta"><time datetime="2027-03-10">10 Mar 2027</time><span class="chip chip--academic">Academic</span></p>')
        ->and($page)->toContain('<p>Students showed <strong>their own</strong> experiments.</p>')
        ->and($page)->not->toContain('The short note.')
        // The cover first (past-cover), then the others by position; each links to its large copy for the lightbox.
        ->and($page)->toContain('<a class="album-item past-cover" href="'.$copy($second, 1600).'" aria-label="Science fair, photo 1 of 3"><span class="photo has-img" style="background-image:url(\''.$copy($second, 480).'\')"></span></a>')
        ->and($page)->toContain('<a class="album-item" href="'.$copy($first, 1600).'" aria-label="Science fair, photo 2 of 3">')
        ->and($page)->toContain('<a class="album-item" href="'.$copy($third, 1600).'" aria-label="Science fair, photo 3 of 3">')
        ->and(strpos($page, $copy($first, 1600)))->toBeLessThan((int) strpos($page, $copy($third, 1600)))
        ->and($page)->toContain('<dialog class="lightbox" id="lightbox"')
        ->and($page)->not->toContain('—');

    // With no write-up, the note shows; with no photos, no photo block.
    publishedEvent($a, ['title' => 'Quiet day', 'starts_on' => '2027-03-05', 'note' => 'Nothing to see.']);
    $page = (string) http()->get(siteUrl($a, $mode, '/events'))->assertOk()->getContent();
    expect($page)->toContain('<p>Nothing to see.</p>')
        ->and(substr_count($page, '<div class="past-photos">'))->toBe(1);
})->with('site modes');

it('never shows a draft event or its photos', function (string $mode): void {
    $a = Website::school('hillview.test');
    $b = Website::school('riverside.test');
    http()->travelTo(CarbonImmutable::parse('2027-03-20 12:00', 'Asia/Thimphu'));
    $pastDraft = draftEvent($a, ['title' => 'Past draft', 'slug' => 'past-draft', 'starts_on' => '2027-03-01']);
    $photos = photosOfEvent($a, $pastDraft, 2, publish: false);
    draftEvent($a, ['title' => 'Coming draft', 'slug' => 'coming-draft', 'starts_on' => '2027-04-01']);
    publishedEvent($b, ['title' => 'Riverside fair', 'slug' => 'fair', 'starts_on' => '2027-04-02']);
    publishedEvent($b, ['title' => 'Riverside past', 'starts_on' => '2027-03-02']);
    publishedEvent($a, ['title' => 'Hillview fair', 'slug' => 'fair', 'starts_on' => '2027-04-03']);

    $page = (string) http()->get(siteUrl($a, $mode, '/events'))->assertOk()->getContent();
    expect(upcomingTitles($page))->toBe(['Hillview fair'])
        ->and(pastTitles($page))->toBe([])
        ->and($page)->not->toContain('Past draft', 'Coming draft', 'Riverside')
        ->and($page)->not->toContain($photos[0]->id, $photos[1]->id)
        ->and(Website::publicDisk()->allFiles())->toBe([]);

    http()->get(siteUrl($a, $mode, '/events/past-draft'))->assertNotFound()->assertSee(__('website.public.not_found.title'))->assertDontSee('Past draft');
    http()->get(siteUrl($a, $mode, '/events/coming-draft'))->assertNotFound();
    http()->get(siteUrl($a, $mode, '/events/fair'))->assertOk()->assertSee('Hillview fair')->assertDontSee('Riverside fair');
    http()->get(siteUrl($b, $mode, '/events/fair'))->assertOk()->assertSee('Riverside fair')->assertDontSee('Hillview fair');

    expect(app(CurrentSchool::class)->run($a, fn () => [
        app(PublicSite::class)->event('past-draft'),
        app(PublicSite::class)->upcomingEvents()->pluck('title')->all(),
        app(PublicSite::class)->pastEvents()->all(),
    ]))->toBe([null, ['Hillview fair'], []]);

    // Published, then unpublished: its page answers 404 again, it leaves the list, and its photos leave the disk.
    $was = draftEvent($a, ['title' => 'Was public', 'slug' => 'was-public', 'starts_on' => '2027-03-05']);
    $wasPhotos = photosOfEvent($a, $was, 2);
    http()->get(siteUrl($a, $mode, '/events/was-public'))->assertOk()->assertSee('Was public');
    expect(pastTitles((string) http()->get(siteUrl($a, $mode, '/events'))->getContent()))->toBe(['Was public']);
    Website::publicDisk()->assertExists(Website::copies($wasPhotos[0]));
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    app(UnpublishEvent::class)->handle($was);
    ActsInSchool::none();
    http()->get(siteUrl($a, $mode, '/events/was-public'))->assertNotFound()->assertDontSee('Was public');
    expect((string) http()->get(siteUrl($a, $mode, '/events'))->getContent())->not->toContain('Was public')
        ->and(Website::publicDisk()->allFiles())->toBe([]);

    // A draft shows only in the staff preview, to website.manage, with its photos through private links.
    http()->actingAs(ActsInSchool::userWithRole($a, Role::Principal));
    http()->get("http://localhost/s/{$a->slug}/website/preview/events/{$pastDraft->id}")->assertOk()
        ->assertSee('Past draft')
        ->assertSee(__('website.preview.ribbon'))
        ->assertSee('<meta name="robots" content="noindex">', false);
    $theirs = app(CurrentSchool::class)->run($b, fn () => WebsiteEvent::query()->where('slug', 'fair')->sole());
    http()->get("http://localhost/s/{$a->slug}/website/preview/events/{$theirs->id}")->assertNotFound();
})->with('site modes');

it('gives each event a page with Open Graph tags and its cover photo', function (string $mode): void {
    $a = Website::school('hillview.test');
    http()->travelTo(CarbonImmutable::parse('2027-03-01 12:00', 'Asia/Thimphu'));
    $event = draftEvent($a, ['title' => 'Annual Sports Day', 'slug' => 'annual-sports-day', 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-12', 'starts_at' => '09:00', 'place' => 'School grounds', 'note' => 'Families welcome.']);
    [$first, $second] = photosOfEvent($a, $event, 2);
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    app(SetCoverPhoto::class)->handle($second);
    ActsInSchool::none();
    $host = $mode === 'host' ? 'http://hillview.test' : 'http://localhost';
    $url = siteUrl($a, $mode, '/events/annual-sports-day');

    $page = (string) http()->get($url)->assertOk()->getContent();

    expect($page)->toContain('<title>Annual Sports Day | '.e($a->name).'</title>')
        ->and($page)->toContain('<meta name="description" content="Families welcome.">')
        ->and($page)->toContain('<meta property="og:title" content="Annual Sports Day">')
        // In host mode the stored domain over https (WR102), whatever scheme the request used.
        ->and($page)->toContain('<meta property="og:url" content="'.($mode === 'host' ? 'https://hillview.test/events/annual-sports-day' : $url).'">')
        ->and($page)->toContain('<meta property="og:image" content="'.$host.'/website-media/schools/'.$a->id.'/website/'.$second->id.'/1600.jpg">')
        ->and($page)->toContain('<h1>Annual Sports Day</h1>')
        ->and($page)->toContain('10–12 Mar')
        ->and($page)->toContain('9:00 am')
        ->and($page)->toContain('School grounds')
        ->and($page)->toContain('/website/'.$second->id.'/960.jpg')
        ->and($page)->toContain('/website/'.$first->id.'/1600.jpg');

    // The list links each row to its page.
    $list = (string) http()->get(siteUrl($a, $mode, '/events'))->assertOk()->getContent();
    expect($list)->toContain('href="'.($mode === 'host' ? '' : '/site/'.$a->slug).'/events/annual-sports-day"');

    // With no cover picked, the first photo by position stands in.
    app(CurrentSchool::class)->run($a, fn () => $second->forceFill(['is_cover' => false])->save());
    expect((string) http()->get($url)->getContent())->toContain('<meta property="og:image" content="'.$host.'/website-media/schools/'.$a->id.'/website/'.$first->id.'/1600.jpg">');
})->with('site modes');

it('renders the event list and the past events with JavaScript off', function (string $mode): void {
    $a = Website::school('hillview.test');
    http()->travelTo(CarbonImmutable::parse('2027-03-01 12:00', 'Asia/Thimphu'));
    publishedEvent($a, ['title' => 'Sports Day', 'starts_on' => '2027-03-10', 'starts_at' => '09:00', 'place' => 'School grounds', 'type' => 'school']);
    publishedEvent($a, ['title' => 'Science fair', 'starts_on' => '2027-02-10', 'type' => 'academic']);

    $page = (string) http()->get(siteUrl($a, $mode, '/events'))->assertOk()->getContent();

    // The calendar is an empty shell main.js fills and shows; without it, the list and the past events are the page.
    expect($page)->toContain('<div class="calendar" data-calendar hidden>')
        ->and($page)->toContain('<ul class="events events--page" id="event-list">')
        ->and($page)->toContain('<li class="event-row" data-date="2027-03-10" data-type="school"><time class="date-badge" datetime="2027-03-10"><b>10</b>Mar</time>')
        ->and($page)->toContain('<small>School grounds · 9:00 am</small>')
        ->and($page)->toContain('<span class="chip chip--school">School event</span>')
        ->and($page)->toContain('<article class="past-event" data-date="2027-02-10" data-type="academic">')
        ->and($page)->toContain('<title>'.e(__('website.public.events.title')).' | '.e($a->name).'</title>')
        ->and($page)->not->toContain('Demo note')
        ->and($page)->not->toContain('—');

    // With nothing upcoming, the list says so.
    $b = Website::school('riverside.test');
    $empty = (string) http()->get(siteUrl($b, $mode, '/events'))->assertOk()->getContent();
    expect($empty)->toContain(e(__('website.public.events.none')))
        ->and($empty)->not->toContain('id="past-events"');
})->with('site modes');

it('puts data-end on a row only for an event of several days', function (string $mode): void {
    $a = Website::school('hillview.test');
    http()->travelTo(CarbonImmutable::parse('2027-03-01 12:00', 'Asia/Thimphu'));
    publishedEvent($a, ['title' => 'One day', 'starts_on' => '2027-03-10']);
    publishedEvent($a, ['title' => 'Same day end', 'starts_on' => '2027-03-11', 'ends_on' => '2027-03-11']);
    publishedEvent($a, ['title' => 'Three days', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-22', 'type' => 'holiday']);
    publishedEvent($a, ['title' => 'Over the month', 'starts_on' => '2027-03-30', 'ends_on' => '2027-04-02']);
    publishedEvent($a, ['title' => 'Past three days', 'starts_on' => '2027-02-10', 'ends_on' => '2027-02-12']);

    $page = (string) http()->get(siteUrl($a, $mode, '/events'))->assertOk()->getContent();

    expect($page)->toContain('<li class="event-row" data-date="2027-03-10" data-type="school"><time')
        ->and($page)->toContain('<li class="event-row" data-date="2027-03-11" data-type="school"><time')
        ->and($page)->toContain('<li class="event-row" data-date="2027-03-20" data-end="2027-03-22" data-type="holiday"><time class="date-badge" datetime="2027-03-20"><b>20</b>Mar</time>')
        ->and($page)->toContain('<small>20–22 Mar · All day</small>')
        ->and($page)->toContain('data-date="2027-03-30" data-end="2027-04-02"')
        ->and($page)->toContain('30 Mar–2 Apr')
        ->and($page)->toContain('<article class="past-event" data-date="2027-02-10" data-end="2027-02-12" data-type="school">')
        ->and(substr_count($page, 'data-end='))->toBe(3);

    // main.js reads it (N8 change 3): is-past by the last day, every day of the range marked, and the first month shown
    // is that of the first event not yet over.
    $script = (string) file_get_contents(public_path('website-assets/js/main.js'));
    expect($script)->toContain('dataset.end')
        ->and(str_ends_with(trim($script), "\nwindow.__siteReady = true;"))->toBeTrue();
})->with('site modes');
