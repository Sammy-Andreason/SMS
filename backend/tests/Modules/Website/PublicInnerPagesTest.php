<?php

declare(strict_types=1);

use App\Modules\Website\Actions\PublishPage;
use App\Modules\Website\Actions\SavePageDraft;
use App\Modules\Website\Actions\SavePeopleGroup;
use App\Modules\Website\Actions\SavePerson;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\PageKey;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * About, Academics and Admissions on the public site (website plan W10, Demo to views): rendered from the published
 * page text in the demo's markup, About with Our People and its closing band to Contact, Academics with its closing
 * band to the gallery, Admissions with its FAQ as `details` (open without JavaScript) and the `#inquiry` section the
 * Enrol buttons link to. Every page is asked in both address modes.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

/** A school with the website on and a principal of it signed in. */
function innerSchool(string $domain = 'hillview.test'): School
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
function publishInnerText(PageKey $key, array $input): WebsitePage
{
    $page = WebsitePage::query()->where('key', $key)->first() ?? WebsitePage::factory()->create(['key' => $key]);
    app(SavePageDraft::class)->handle($page, $input);
    app(PublishPage::class)->handle($page->refresh());

    return $page->refresh();
}

/** @return array<string, mixed> the About page's text, every section filled */
function fullAbout(): array
{
    return [
        'head' => ['eyebrow' => 'About', 'title' => 'A school built around the child', 'sub' => 'Established in 2023.'],
        'story' => [
            'photo' => ['id' => null, 'alt' => '', 'upload' => Website::jpeg('campus.jpg')],
            'eyebrow' => 'Our story',
            'heading' => 'Values and learning',
            'text' => "First paragraph of the story.\n\nSecond paragraph, **in bold**.",
        ],
        'welcome' => [
            'photo' => ['id' => null, 'alt' => '', 'upload' => Website::jpeg('principal.jpg')],
            'quote' => '"Every child arrives curious."',
            'message' => 'Welcome to our school.',
            'name' => 'Sonam Choden',
            'title' => 'Principal',
        ],
        'people' => ['heading' => 'Our people', 'line' => 'The board, management and facilitators.'],
        'cta' => ['line' => 'Come and see the school for yourself', 'button' => 'Arrange a visit'],
        'seo' => ['title' => 'About Hillview School', 'description' => 'Who we are.'],
    ];
}

/** @return array<string, mixed> the Academics page's text */
function fullAcademics(): array
{
    return [
        'head' => ['eyebrow' => 'Academics', 'title' => 'How children learn here', 'sub' => 'Place-based education.'],
        'pbe' => [
            'heading' => 'Place-Based Education',
            'line' => 'Every project follows the same arc.',
            'steps' => [
                ['title' => 'Start local', 'text' => 'A theme from our community.'],
                ['title' => 'Investigate', 'text' => 'Observation and inquiry.'],
                ['title' => 'Partner up', 'text' => 'Community organisations join as real-world guides.'],
                ['title' => 'Go global', 'text' => 'Connect findings to the world.'],
            ],
        ],
        'curriculum' => [
            'heading' => 'The curriculum',
            'line' => 'Five clusters.',
            'clusters' => [
                ['title' => 'Languages', 'subjects' => 'English · Dzongkha', 'accent' => false],
                ['title' => 'Signature', 'subjects' => 'Place-Based Learning', 'accent' => true],
            ],
        ],
        'academies' => [
            'heading' => 'The Academies',
            'line' => 'After-school programs.',
            'cards' => [
                ['photo' => ['id' => null, 'alt' => '', 'upload' => Website::jpeg('sports.jpg')], 'title' => 'Sports', 'text' => 'Coaching and play.'],
                ['photo' => ['id' => null, 'alt' => ''], 'title' => 'Performing Arts', 'text' => 'Music and dance.'],
                ['photo' => ['id' => null, 'alt' => ''], 'title' => 'Fine Arts', 'text' => 'Making, hands first.'],
            ],
        ],
        'cta' => ['line' => 'See a school day in pictures', 'button' => 'Visit the gallery'],
    ];
}

/** @return array<string, mixed> the Admissions page's text */
function fullAdmissions(): array
{
    return [
        'head' => ['eyebrow' => 'Admissions', 'title' => 'Joining the school', 'sub' => 'Four simple steps.'],
        'steps' => [
            ['title' => 'Enquire', 'text' => 'Send the inquiry form below.'],
            ['title' => 'Visit', 'text' => 'Tour the campus and meet our facilitators.'],
            ['title' => 'Apply', 'text' => 'Complete the application.'],
            ['title' => 'Enrol', 'text' => 'Confirm the place.'],
        ],
        'documents' => ['heading' => 'What you\'ll need', 'items' => [
            ['label' => 'Birth certificate', 'text' => 'or CID copy of the child.'],
            ['label' => 'Two passport photos', 'text' => 'of the child.'],
        ]],
        'faq' => ['heading' => 'Frequently asked', 'items' => [
            ['question' => 'Which grades do you offer?', 'answer' => 'Six grade levels. <script>alert(1)</script>'],
            ['question' => 'What are the school hours?', 'answer' => 'Weekday mornings and afternoons.'],
        ]],
        'enquiry' => ['heading' => 'Admission inquiry', 'line' => 'Tell us a little about your child.'],
    ];
}

it('renders About, Academics and Admissions from their published content in the demo\'s markup', function (string $mode): void {
    $school = innerSchool();
    publishInnerText(PageKey::About, fullAbout());
    publishInnerText(PageKey::Academics, fullAcademics());
    publishInnerText(PageKey::Admissions, fullAdmissions());
    $group = app(SavePeopleGroup::class)->handle(null, 'Board members');
    app(SavePerson::class)->handle(null, $group, ['name' => 'Karma Dorji', 'role' => 'Chairperson', 'photo' => null, 'remove_photo' => false]);
    ActsInSchool::none();
    $prefix = $mode === 'host' ? '' : '/site/'.$school->slug;

    $about = (string) http()->get(siteUrl($school, $mode, '/about'))->assertOk()
        ->assertSee('<title>About Hillview School</title>', false)
        ->assertSee('<meta name="description" content="Who we are.">', false)
        ->assertSeeInOrder([
            '<section class="page-head">', '<span class="eyebrow">About</span>', '<h1>A school built around the child</h1>', '<p class="page-sub">Established in 2023.</p>',
            '<div class="container split reveal">', 'class="photo has-img" role="img" aria-label="Values and learning"', '/960.jpg', '<span class="eyebrow">Our story</span>', '<h2>Values and learning</h2>', '<p>First paragraph of the story.</p>', '<strong>in bold</strong>',
            '<section class="section section--tint">', '<div class="container welcome reveal">', 'class="photo photo--portrait has-img" role="img" aria-label="Sonam Choden"', '<span class="eyebrow">'.e(__('website.public.about.welcome')).'</span>',
            '<h2>&quot;Every child arrives curious.&quot;</h2>', '<p>Welcome to our school.</p>', '<p class="welcome-sign"><strong>Sonam Choden</strong><br><small>Principal</small></p>',
            '<div class="section-head">', '<h2>Our people</h2>', '<p>The board, management and facilitators.</p>', '<h3 class="people-group-head">Board members</h3>', '<strong>Karma Dorji</strong><br><small>Chairperson</small>',
        ], false)
        ->getContent();
    expect($about)->not->toContain('data-label')->and($about)->not->toContain("\u{2014}");

    $academics = (string) http()->get(siteUrl($school, $mode, '/academics'))->assertOk()
        ->assertSeeInOrder([
            '<h1>How children learn here</h1>',
            '<h2>Place-Based Education</h2>', '<p>Every project follows the same arc.</p>', '<div class="pbe-strip reveal">',
            '<div class="pbe-step"><span class="step-num">1</span><strong>Start local</strong><p>A theme from our community.</p></div>',
            '<div class="pbe-step"><span class="step-num">4</span><strong>Go global</strong>',
            '<h2>The curriculum</h2>', '<div class="cluster-grid reveal">', '<div class="cluster"><h3>Languages</h3><p>English · Dzongkha</p></div>', '<div class="cluster cluster--accent"><h3>Signature</h3><p>Place-Based Learning</p></div>',
            '<section class="section" id="academies">', '<h2>The Academies</h2>', '<div class="cards reveal">', '<div class="card">', 'aria-label="Sports"', '<div class="card-body"><h3>Sports</h3><p>Coaching and play.</p></div>', '<h3>Fine Arts</h3>',
            '<section class="cta-band">', '<h2>See a school day in pictures</h2>', '<a class="btn btn--white" href="'.$prefix.'/gallery">Visit the gallery</a>',
        ], false)
        ->getContent();
    // The title falls back to the page's name and the school's; the cards are not links; a card with no photo has none.
    expect($academics)->toContain('<title>'.e(__('website.pages.name.academics')).' | '.e($school->name).'</title>')
        ->and(substr_count($academics, 'class="photo'))->toBe(1)
        ->and($academics)->not->toContain('<a class="card"');

    http()->get(siteUrl($school, $mode, '/admissions'))->assertOk()
        ->assertSeeInOrder([
            '<h1>Joining the school</h1>', '<p class="page-sub">Four simple steps.</p>',
            '<div class="steps reveal">', '<div class="step"><span class="step-num">1</span><strong>Enquire</strong><p>Send the inquiry form below.</p></div>', '<span class="step-num">4</span><strong>Enrol</strong>',
            '<section class="section section--tint">', '<div class="container split">', '<h2>What you&#039;ll need</h2>', '<ul class="points">', '<li><b>Birth certificate</b> or CID copy of the child.</li>', '<li><b>Two passport photos</b> of the child.</li>',
            '<h2>Frequently asked</h2>', '<div class="faq">', '<summary>Which grades do you offer?</summary>',
            '<section class="section" id="inquiry">', '<div class="container form-wrap">', '<h2>Admission inquiry</h2>', '<p>Tell us a little about your child.</p>',
        ], false)
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertDontSee('cta-band', false);
})->with('site modes');

it('ends About with its closing band, its button to Contact', function (string $mode): void {
    $school = innerSchool();
    publishInnerText(PageKey::About, fullAbout());
    ActsInSchool::none();
    $prefix = $mode === 'host' ? '' : '/site/'.$school->slug;

    $html = (string) http()->get(siteUrl($school, $mode, '/about'))->assertOk()
        ->assertSeeInOrder(['<section class="cta-band">', '<div class="container">', '<h2>Come and see the school for yourself</h2>', '<a class="btn btn--white" href="'.$prefix.'/contact">Arrange a visit</a>', '</main>'], false)
        ->getContent();

    // The band is the page's last section, and with no one named the people section is left out.
    expect(substr($html, strrpos($html, '<section') ?: 0))->toStartWith('<section class="cta-band">')
        ->and($html)->not->toContain('people-group');

    // No line, no band.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    publishInnerText(PageKey::About, [...fullAbout(), 'cta' => ['line' => '', 'button' => 'Arrange a visit']]);
    ActsInSchool::none();
    http()->get(siteUrl($school, $mode, '/about'))->assertOk()->assertDontSee('cta-band', false);
})->with('site modes');

it('renders the FAQ as details elements that open without JavaScript', function (string $mode): void {
    $school = innerSchool();
    publishInnerText(PageKey::Admissions, fullAdmissions());
    ActsInSchool::none();

    $html = (string) http()->get(siteUrl($school, $mode, '/admissions'))->assertOk()
        ->assertSeeInOrder([
            '<div class="faq">',
            '<details>', '<summary>Which grades do you offer?</summary>', '<p>Six grade levels.', '</details>',
            '<details>', '<summary>What are the school hours?</summary>', '<p>Weekday mornings and afternoons.</p>', '</details>',
        ], false)
        ->getContent();
    // Native details: nothing needs a script to open them, and none starts hidden.
    expect(substr_count($html, '<details>'))->toBe(2)
        ->and($html)->not->toContain('<details hidden')
        ->and($html)->not->toContain('data-faq');

    // No questions: no FAQ block, the documents still shown.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    publishInnerText(PageKey::Admissions, [...fullAdmissions(), 'faq' => ['heading' => 'Frequently asked', 'items' => []]]);
    ActsInSchool::none();
    http()->get(siteUrl($school, $mode, '/admissions'))->assertOk()->assertDontSee('<div class="faq">', false)->assertSee('<b>Birth certificate</b>', false);
})->with('site modes');

it('renders the three pages and their previews with empty sections when the school has no page rows', function (string $mode): void {
    $school = Website::school();

    foreach (['/about' => 'about', '/academics' => 'academics', '/admissions' => 'admissions'] as $path => $key) {
        $html = (string) http()->get(siteUrl($school, $mode, $path))->assertOk()
            ->assertSee('<h1>'.e(__('website.pages.name.'.$key)).'</h1>', false)
            ->getContent();
        expect($html)->not->toContain('data-label')
            ->and($html)->not->toContain('<h1></h1>')
            ->and($html)->not->toContain('<h2></h2>')
            ->and($html)->not->toContain('cta-band');
    }
    // The Enrol buttons' target is there even with no text.
    http()->get(siteUrl($school, $mode, '/admissions'))->assertSee('id="inquiry"', false);

    // Each page's preview, with the striped placeholder where a photo box is empty.
    http()->actingAs(ActsInSchool::userWithRole($school, Role::Principal));
    http()->get("http://localhost/s/{$school->slug}/website/pages")->assertOk();
    $pages = app(CurrentSchool::class)->run($school, fn () => WebsitePage::query()->whereIn('key', [PageKey::About, PageKey::Academics, PageKey::Admissions])->get());
    expect($pages)->toHaveCount(3);
    foreach ($pages as $page) {
        http()->get("http://localhost/s/{$school->slug}/website/preview/pages/{$page->id}")->assertOk()->assertSee(__('website.preview.ribbon'))
            ->assertSee('<h1>'.e($page->key->label()).'</h1>', false);
    }
})->with('site modes');

it('previews a draft of About with its photos striped where empty, and the people as the site shows them', function (): void {
    $school = innerSchool();
    $page = publishInnerText(PageKey::About, fullAbout());
    app(SavePageDraft::class)->handle($page, ['head' => ['title' => 'A new heading'], 'story' => ['heading' => 'Our story', 'text' => 'Draft words.']]);
    $group = app(SavePeopleGroup::class)->handle(null, 'Board members');
    app(SavePerson::class)->handle(null, $group, ['name' => 'Karma Dorji', 'role' => 'Chairperson', 'photo' => null, 'remove_photo' => false]);
    app(SavePerson::class)->handle(null, $group, ['name' => null, 'role' => 'Board Member', 'photo' => null, 'remove_photo' => false]);

    http()->actingAs(ActsInSchool::userWithRole($school, Role::Principal));
    $html = (string) http()->get("http://localhost/s/{$school->slug}/website/preview/pages/{$page->id}")->assertOk()
        ->assertSeeInOrder(['<h1>A new heading</h1>', 'data-label="Our story"', '<p>Draft words.</p>', '<strong>Karma Dorji</strong>'], false)
        ->getContent();
    expect($html)->not->toContain('Board Member');

    // The public page still shows the published text.
    ActsInSchool::none();
    http()->get(siteUrl($school, 'host', '/about'))->assertOk()->assertSee('<h1>A school built around the child</h1>', false)->assertDontSee('A new heading');
});
