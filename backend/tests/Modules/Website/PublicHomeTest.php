<?php

declare(strict_types=1);

use App\Modules\Website\Actions\PublishPage;
use App\Modules\Website\Actions\SavePageDraft;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PageKey;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * The home page, the Contact page and the footer on the public site (website plan W9, Demo to views): rendered from
 * the published page text in the demo's sections and classes, with the next events, the latest posts and the
 * gallery's covers; an empty box leaves its section (or its photo) out, and only the staff preview shows the striped
 * placeholder. Every page is asked in both address modes.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

/** A school with the website on and a principal of it signed in. */
function homeSchool(string $domain = 'hillview.test'): School
{
    $school = Website::school($domain);
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    return $school;
}

/**
 * Publishes $input as the current school's page $key (its row made when missing).
 *
 * @param  array<string, mixed>  $input
 */
function publishHomeText(PageKey $key, array $input): WebsitePage
{
    $page = WebsitePage::query()->where('key', $key)->first() ?? WebsitePage::factory()->create(['key' => $key]);
    app(SavePageDraft::class)->handle($page, $input);
    app(PublishPage::class)->handle($page->refresh());

    return $page->refresh();
}

/** @return array<string, mixed> the home page's text, every section filled */
function fullHome(): array
{
    return [
        'hero' => [
            'photo' => ['id' => null, 'alt' => '', 'upload' => Website::jpeg('hero.jpg')],
            'eyebrow' => 'Thimphu, Bhutan',
            'headline' => "Locally rooted.\nGlobally competent.",
            'subline' => 'Place-based education.',
            'primary' => ['label' => 'Enrol your child', 'target' => 'enquiry'],
            'secondary' => ['label' => 'Explore academics', 'target' => 'academics'],
        ],
        'stats' => [['value' => '150+', 'label' => 'Students'], ['value' => '30+', 'label' => 'Facilitators'], ['value' => '7', 'label' => 'Grades'], ['value' => '10+', 'label' => 'Academy programs']],
        'quotes' => [['text' => 'Education is the key.', 'name' => 'A Principal', 'title' => 'Principal', 'portrait' => ['id' => null, 'alt' => '', 'upload' => Website::jpeg('principal.jpg')]]],
        'why' => [
            'photo' => ['id' => null, 'alt' => 'Hands-on learning', 'upload' => Website::jpeg('why.jpg')],
            'eyebrow' => 'Why us',
            'heading' => 'Learning that starts in our own valley',
            'text' => 'Lessons begin with what students know.',
            'points' => [['label' => 'Real-world projects', 'text' => 'learning happens inside and outside the classroom.']],
        ],
        'academies' => [
            'heading' => 'The Academies',
            'line' => 'After-school programs.',
            'cards' => [
                ['photo' => ['id' => null, 'alt' => '', 'upload' => Website::jpeg('sports.jpg')], 'title' => 'Sports', 'line' => 'Coaching and play.'],
                ['photo' => ['id' => null, 'alt' => ''], 'title' => 'Performing Arts', 'line' => 'Music and dance.'],
                ['photo' => ['id' => null, 'alt' => ''], 'title' => 'Fine Arts', 'line' => 'Making, hands first.'],
            ],
        ],
        'cta' => ['line' => 'Ready to give your child a locally rooted education?', 'button' => 'Start admission'],
        'seo' => ['title' => 'Hillview School: locally rooted', 'description' => 'Place-based education in Thimphu.'],
    ];
}

it('renders the home page from its published content in the demo\'s sections and classes', function (string $mode): void {
    $school = homeSchool();
    publishHomeText(PageKey::Home, fullHome());
    ActsInSchool::none();
    $prefix = $mode === 'host' ? '' : '/site/'.$school->slug;

    $html = (string) http()->get(siteUrl($school, $mode, '/'))->assertOk()
        ->assertSee('<title>Hillview School: locally rooted</title>', false)
        ->assertSee('<meta name="description" content="Place-based education in Thimphu.">', false)
        ->assertSee('<meta property="og:image" content="', false)
        ->assertSeeInOrder([
            '<section class="hero" aria-label="', 'linear-gradient(rgba(2,140,190,.45), rgba(3,198,246,.55)), url(', '/1600.jpg', '<span class="eyebrow eyebrow--light">Thimphu, Bhutan</span>',
            '<h1>Locally rooted.<br>Globally competent.</h1>', '<p class="lede">Place-based education.</p>',
            '<section class="stats"', '<div class="stat"><b>150+</b><span>Students</span></div>', '<div class="stat"><b>10+</b><span>Academy programs</span></div>',
            '<div class="container quotes" data-carousel>', '<blockquote class="quote">', '<p>Education is the key.</p>', 'quote-portrait', '<cite>A Principal <small>Principal</small></cite>',
            '<div class="container split reveal">', 'role="img" aria-label="Hands-on learning"', '<span class="eyebrow">Why us</span>', '<h2>Learning that starts in our own valley</h2>', '<ul class="points">', '<li><b>Real-world projects</b>: learning happens inside and outside the classroom.</li>',
            '<h2>The Academies</h2>', '<div class="cards reveal">', '<a class="card" href="'.$prefix.'/academics#academies">', 'role="img" aria-label="Sports"', '<h3>Sports</h3><p>Coaching and play.</p>', '<h3>Performing Arts</h3>', '<h3>Fine Arts</h3>',
            '<section class="cta-band">', '<h2>Ready to give your child a locally rooted education?</h2>', '<a class="btn btn--white" href="'.$prefix.'/admissions#inquiry">Start admission</a>',
        ], false)
        ->getContent();

    // A card with no photo has no photo block (and no empty label pill), and no em dash is printed.
    expect(substr_count($html, 'class="card"'))->toBe(3)
        ->and($html)->not->toContain('data-label')
        ->and($html)->not->toContain("\u{2014}");
})->with('site modes');

it('leaves out a section photo that is empty, and shows the striped placeholder only in preview', function (string $mode): void {
    $school = homeSchool();
    $page = publishHomeText(PageKey::Home, ['why' => ['heading' => 'Why us', 'text' => 'Because.'], 'hero' => ['headline' => 'Rooted']]);
    ActsInSchool::none();

    $public = (string) http()->get(siteUrl($school, $mode, '/'))->assertOk()->assertSee('<h2>Why us</h2>', false)->getContent();
    expect($public)->not->toContain('data-label')
        ->and($public)->not->toContain('class="photo')
        // The hero keeps the demo's gradient alone.
        ->and($public)->toContain('style="background-image: linear-gradient(rgba(2,140,190,.45), rgba(3,198,246,.55))"')
        // Empty sections are left out.
        ->and($public)->not->toContain('class="stats"')
        ->and($public)->not->toContain('data-carousel')
        ->and($public)->not->toContain('cta-band');

    http()->actingAs(ActsInSchool::userWithRole($school, Role::Principal));
    http()->get("http://localhost/s/{$school->slug}/website/preview/pages/{$page->id}")->assertOk()
        ->assertSee('<div class="photo" data-label="Why us"', false);
})->with('site modes');

it('shows the next three upcoming events and the latest three posts', function (string $mode): void {
    $school = homeSchool();
    $today = app(SchoolClock::class)->today();
    foreach ([5 => 'Fifth day', 1 => 'First day', 3 => 'Third day', 9 => 'Ninth day'] as $days => $title) {
        WebsiteEvent::factory()->published()->create(['title' => $title, 'slug' => Str::slug($title), 'starts_on' => $today->addDays($days)->toDateString()]);
    }
    WebsiteEvent::factory()->published()->create(['title' => 'Long past', 'slug' => 'long-past', 'starts_on' => $today->subDays(30)->toDateString()]);
    foreach (['2026-10-01' => 'Oldest post', '2026-10-05' => 'Second post', '2026-10-09' => 'Third post', '2026-10-12' => 'Newest post'] as $day => $title) {
        WebsitePost::factory()->published()->create(['title' => $title, 'slug' => Str::slug($title), 'shown_on' => $day]);
    }
    WebsitePost::factory()->create(['title' => 'Draft post', 'slug' => 'draft-post', 'shown_on' => '2026-12-31']);
    ActsInSchool::none();
    $prefix = $mode === 'host' ? '' : '/site/'.$school->slug;

    $html = (string) http()->get(siteUrl($school, $mode, '/'))->assertOk()
        ->assertSeeInOrder([
            '<div class="container news-events reveal">', __('website.public.home.events'), 'First day', 'Third day', 'Fifth day', 'href="'.$prefix.'/events"',
            __('website.public.home.news'), 'Newest post', 'Third post', 'Second post', 'href="'.$prefix.'/news"',
        ], false)
        ->getContent();

    expect($html)->not->toContain('Ninth day')
        ->and($html)->not->toContain('Long past')
        ->and($html)->not->toContain('Oldest post')
        ->and($html)->not->toContain('Draft post');
})->with('site modes');

it('takes the footer and contact details from the site page', function (string $mode): void {
    $school = homeSchool();
    publishHomeText(PageKey::Site, [
        'logo' => ['id' => null, 'alt' => '', 'upload' => Website::jpeg('logo.jpg', 200, 200)],
        'name' => ['line1' => 'Hillview', 'line2' => 'School'],
        'email' => 'Office@Hillview.test',
        'phone' => '02-322456',
        'facebook' => 'https://www.facebook.com/hillview',
        'footer' => ['line' => 'Rooted in the valley.', 'address' => 'Hill Road, Thimphu', 'copyright' => '© 2026 Hillview School'],
    ]);
    publishHomeText(PageKey::Contact, [
        'head' => ['eyebrow' => 'Contact', 'title' => 'Come and find us', 'sub' => 'We would love to show you around.'],
        'heading' => 'Get in touch',
        'place' => 'Hill Road, Thimphu, Bhutan',
        'address' => 'Hill Road, Thimphu, Bhutan',
        'message' => ['heading' => 'Quick message'],
    ]);
    ActsInSchool::none();
    $prefix = $mode === 'host' ? '' : '/site/'.$school->slug;

    foreach (['/', '/contact', '/news'] as $path) {
        http()->get(siteUrl($school, $mode, $path))->assertOk()
            ->assertSeeInOrder(['<a class="brand" href="', '<img src="', '/480.jpg" alt="Hillview"', '<span>Hillview<br><small>School</small></span>'], false)
            ->assertSeeInOrder(['<footer class="site-footer">', '<p>Rooted in the valley.<br>Hill Road, Thimphu</p>', '<a href="mailto:office@hillview.test">office@hillview.test</a>', '<a href="https://www.facebook.com/hillview" target="_blank" rel="noopener">Facebook</a>', '<a href="'.$prefix.'/contact">'.__('website.public.footer.map').'</a>', '<p>© 2026 Hillview School</p>'], false);
    }

    http()->get(siteUrl($school, $mode, '/contact'))->assertOk()
        ->assertSee('<title>Contact | '.e($school->name).'</title>', false)
        ->assertSeeInOrder(['<span class="eyebrow">Contact</span>', '<h1>Come and find us</h1>', '<p class="page-sub">We would love to show you around.</p>'], false)
        ->assertSeeInOrder(['<div class="container contact-grid">', '<div class="map-frame">', 'src="https://www.google.com/maps?q=Hill+Road%2C+Thimphu%2C+Bhutan&amp;output=embed"', '<h2>Get in touch</h2>', '<ul class="points contact-list">',
            '<li><b>'.__('website.public.contact.email').'</b>: <a href="mailto:office@hillview.test">office@hillview.test</a></li>',
            '<li><b>'.__('website.public.contact.phone').'</b>: <a href="tel:+9752322456">+9752322456</a></li>',
            '<li><b>'.__('website.public.contact.address').'</b>: Hill Road, Thimphu, Bhutan</li>',
            '<li><b>Facebook</b>: <a href="https://www.facebook.com/hillview" target="_blank" rel="noopener">', '<h3>Quick message</h3>', '<form class="form"', 'name="message"'], false);
})->with('site modes');

it('renders every public page and preview with empty sections when the school has no page rows', function (string $mode): void {
    $school = Website::school();
    expect(app(CurrentSchool::class)->run($school, fn (): int => WebsitePage::query()->count()))->toBe(0);

    foreach (['/', '/contact', '/events', '/news', '/gallery'] as $path) {
        $html = (string) http()->get(siteUrl($school, $mode, $path))->assertOk()->assertSee($school->name)->getContent();
        expect($html)->not->toContain('data-label')->and($html)->not->toContain('<h1></h1>');
    }
    // The fixed heads stand in while the page text is empty.
    http()->get(siteUrl($school, $mode, '/events'))->assertSee(__('website.public.events.heading'));
    http()->get(siteUrl($school, $mode, '/gallery'))->assertSee(__('website.public.gallery.heading', ['school' => $school->name]));

    http()->actingAs(ActsInSchool::userWithRole($school, Role::Principal));
    http()->get("http://localhost/s/{$school->slug}/website/preview")->assertOk()->assertSee(__('website.preview.ribbon'));
    // Opening the Pages list makes the rows; each page's preview then renders.
    http()->get("http://localhost/s/{$school->slug}/website/pages")->assertOk();
    $pages = app(CurrentSchool::class)->run($school, fn () => WebsitePage::query()->get());
    expect($pages)->toHaveCount(count(PageKey::cases()));
    foreach ($pages as $page) {
        http()->get("http://localhost/s/{$school->slug}/website/preview/pages/{$page->id}")->assertOk()->assertSee(__('website.preview.ribbon'));
    }
})->with('site modes');
