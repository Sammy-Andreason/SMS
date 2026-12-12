<?php

declare(strict_types=1);

use App\Modules\Website\Actions\EnsurePages;
use App\Modules\Website\Actions\LoadStartingContent;
use App\Modules\Website\Actions\SavePageDraft;
use App\Modules\Website\Actions\SwitchWebsiteOn;
use App\Modules\Website\Jobs\WritePhotoRenditions;
use App\Modules\Website\Livewire\Start;
use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsiteMessage;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePeopleGroup;
use App\Modules\Website\Models\WebsitePerson;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PageKey;
use App\Modules\Website\Pages\PageContent;
use App\Modules\Website\Pages\PageSchema;
use App\Modules\Website\Queries\PublicSite;
use App\Modules\Website\Queries\WebsiteContent;
use App\Modules\Website\StartingContent\StartingContent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Notifications\Mail\NoticeMail;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\ArchitectureRules;
use Tests\Support\Website;

/**
 * The starting content (website plan W12, design "Starting content"): the frozen demo's pages, posts, events, albums
 * and Our People, loaded through the module's own Actions when the website is first switched on, or from the start
 * page while the website holds nothing. Its photos are read from the configured root (phpunit.xml points it at three
 * small fixture images under tests/Fixtures/website-photos; one test reads the real set from website-demo/assets).
 */
afterEach(function (): void {
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

/**
 * A school with its own domain, the website on unless $on is false, and a principal of it signed in. It is the school
 * the starting content belongs to (config `sites.starting_content_school`) unless $named is false.
 */
function startingSchool(bool $on = true, string $domain = 'hillview.test', bool $named = true): School
{
    $school = Website::school($domain, on: $on);
    if ($named) {
        config(['sites.starting_content_school' => $school->slug]);
    }
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    return $school;
}

/** Every text of the starting content, as one string. */
function startingText(): string
{
    return (string) json_encode([
        StartingContent::pages(), StartingContent::posts(), StartingContent::events(), StartingContent::albums(), StartingContent::people(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** Every text the current school's website holds, as one string. */
function storedWebsiteText(): string
{
    return (string) json_encode([
        WebsitePage::query()->get(['published', 'draft'])->toArray(),
        WebsitePost::query()->get(['title', 'summary', 'body_source', 'body_html', 'job_type'])->toArray(),
        WebsiteEvent::query()->get(['title', 'place', 'note', 'write_up_source', 'write_up_html'])->toArray(),
        WebsiteAlbum::query()->pluck('name')->all(),
        WebsitePhoto::query()->get(['alt', 'caption'])->toArray(),
        WebsitePeopleGroup::query()->pluck('name')->all(),
        WebsitePerson::query()->get(['name', 'role'])->toArray(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * What the starting content may never carry into public text.
 *
 * @return list<string>
 */
function demoLeftovers(): array
{
    return ["\u{2014}", 'Name Surname', 'Demo note', 'REPLACE', 'CONFIRM', '(Demo mode'];
}

/** The photo id in the published box at $path of the current school's page $key. */
function startingPhotoId(PageKey $key, string $path): ?string
{
    $id = data_get(WebsitePage::query()->where('key', $key)->firstOrFail()->published, $path.'.id');

    return is_string($id) ? $id : null;
}

/**
 * The starting content's text at $path (`site.email`), escaped as a page shows it unless $raw: the demo school's own
 * name, links and initials are read from the content, never typed in a test.
 */
function demoText(string $path, bool $raw = false): string
{
    $value = data_get(StartingContent::pages(), $path);

    return is_string($value) ? ($raw ? $value : e($value)) : throw new LogicException("No starting text at {$path}.");
}

/** The published text of the current school's page $key. */
function startingPage(PageKey $key): PageContent
{
    return PageContent::of(WebsitePage::query()->where('key', $key)->firstOrFail()->published, []);
}

it('loads the demo\'s pages, posts, events, albums and people when the website is switched on, once', function (): void {
    startingSchool(on: false);
    Queue::fake();

    app(SwitchWebsiteOn::class)->handle();

    // Every page published, as the demo has it.
    expect(WebsitePage::query()->whereNotNull('published_at')->whereNull('draft')->count())->toBe(9)
        ->and(startingPage(PageKey::Home)->text('hero.headline'))->toBe("Locally rooted.\nGlobally competent.")
        ->and(startingPage(PageKey::Site)->text('email'))->toBe(demoText('site.email', raw: true))
        ->and(startingPage(PageKey::Admissions)->items('faq.items'))->toHaveCount(5)
        ->and(startingPage(PageKey::Admissions)->items('documents.items'))->toHaveCount(5);

    // The eight posts, the thirteen events and the three albums, all published; the three groups and twelve people.
    expect(WebsitePost::query()->where('status', 'published')->count())->toBe(8)
        ->and(WebsitePost::query()->where('title', 'Sports Academy wins inter-school meet')->sole()->body_source)->toContain('[gallery](/gallery)')
        ->and(WebsitePost::query()->where('kind', 'vacancy')->whereNotNull('apply_by')->count())->toBe(2)
        ->and(WebsiteEvent::query()->where('status', 'published')->count())->toBe(13)
        ->and(WebsiteEvent::query()->where('title', 'Science fair')->sole()->write_up_source)->toContain('experiments and projects')
        ->and(WebsiteAlbum::query()->orderBy('position')->pluck('name')->all())->toBe(['Academies & clubs', 'Outdoor learning', 'Campus life'])
        ->and(WebsitePeopleGroup::query()->orderBy('position')->pluck('name')->all())->toBe(['Board members', 'Management team', 'Facilitators'])
        ->and(WebsitePerson::query()->count())->toBe(12);

    // The three fixture photos (logo, hero, principal) where the content names them: the logo, the hero, the home
    // quote's and the welcome's portrait, the principal's row; each published one queued for its public copies.
    expect(WebsitePhoto::query()->count())->toBe(5)
        ->and(startingPhotoId(PageKey::Site, 'logo'))->not->toBeNull()
        ->and(startingPhotoId(PageKey::Home, 'hero.photo'))->not->toBeNull()
        ->and(startingPhotoId(PageKey::Home, 'why.photo'))->toBeNull();
    Queue::assertPushed(WritePhotoRenditions::class, 5);
    expect(app(WebsiteContent::class)->isEmpty())->toBeFalse();

    // Once: switching on again changes nothing, and a second load is refused in words.
    app(SwitchWebsiteOn::class)->handle();
    expect(WebsitePost::query()->count())->toBe(8)->and(WebsitePhoto::query()->count())->toBe(5);
    expect(fn () => app(LoadStartingContent::class)->handle())
        ->toThrow(fn (FieldError $e) => expect([$e->field, $e->messageKey])->toBe(['form', 'website.start.has_content']));
    expect(WebsitePost::query()->count())->toBe(8);
});

it('offers the load on the start page when the website was switched on from the Settings modules screen', function (): void {
    $school = Website::school('hillview.test', on: false);
    config(['sites.starting_content_school' => $school->slug]);
    ActsInSchool::setupAdmin($school);
    Queue::fake();

    // The school admin's switch on the Settings modules screen loads nothing.
    app(SwitchModule::class)->handle('website', true);
    expect(app(WebsiteContent::class)->isEmpty())->toBeTrue();

    Livewire::test(Start::class)->assertSee(__('website.start.on'))->assertSee(__('website.start.load'))
        ->call('load')->assertHasNoErrors();

    expect(WebsitePost::query()->count())->toBe(8)
        ->and(WebsitePage::query()->whereNotNull('published_at')->count())->toBe(9);
    Livewire::test(Start::class)->assertSee(__('website.start.on'))->assertDontSee(__('website.start.load'));

    // Not offered, and refused, once the website holds content.
    Livewire::test(Start::class)->call('load')->assertHasErrors(['formError' => __('website.start.has_content')]);
});

it('still loads after the Pages screen was opened first and made empty page rows', function (): void {
    startingSchool();
    Queue::fake();
    app(EnsurePages::class)->handle();
    expect(WebsitePage::query()->count())->toBe(9)
        ->and(app(WebsiteContent::class)->isEmpty())->toBeTrue();

    app(LoadStartingContent::class)->handle();

    expect(WebsitePage::query()->count())->toBe(9)
        ->and(WebsitePage::query()->whereNotNull('published_at')->count())->toBe(9)
        ->and(startingPage(PageKey::About)->text('head.title'))->toBe('A school built around the child');
});

it('says facilitator in the four reworded places and never the banned word', function (): void {
    $pages = StartingContent::pages();
    $events = collect(StartingContent::events())->pluck('title')->all();

    expect($events)->toContain('Parent–facilitator conferences')
        ->and(data_get($pages, 'home.why.points.2.text'))->toBe('facilitators guide the learning, so children feel in control of their education.')
        ->and(data_get($pages, 'academics.pbe.steps.2.text'))->toBe('Community organisations and businesses join as real-world guides.')
        ->and(data_get($pages, 'academics.curriculum.clusters.4.subjects'))->toContain('expert facilitators from around the world');

    $word = 'teach'.'er';
    expect(ArchitectureRules::containsBannedWord(startingText()))->toBeFalse()
        ->and(mb_stripos(startingText(), $word))->toBeFalse();

    // And as stored, once loaded.
    startingSchool();
    Queue::fake();
    app(LoadStartingContent::class)->handle();
    expect(ArchitectureRules::containsBannedWord(storedWebsiteText()))->toBeFalse()
        ->and(storedWebsiteText())->toContain('Parent–facilitator conferences', 'real-world guides', 'expert facilitators from around the world');
});

it('carries no em dash, no "Name Surname" and no "Demo note" into any public text', function (): void {
    foreach (demoLeftovers() as $leftover) {
        expect(startingText())->not->toContain($leftover);
    }

    // Each page's text is valid as SavePageDraft takes it (its photo boxes' files aside).
    foreach (StartingContent::pages() as $key => $input) {
        $page = PageKey::from($key);
        foreach (PageSchema::expanded($page, $input) as $path => $box) {
            $photo = $box->kind === 'photo' ? data_get($input, $path) : null;
            if (is_array($photo)) {
                expect(array_keys($photo))->toBe(['id', 'alt', 'upload']);
                unset($photo['upload']);
                $input = PageSchema::set($input, $path, $photo);
            }
        }
        expect(PageContent::validated($page, $input))->toBeArray();
    }

    startingSchool();
    Queue::fake();
    app(LoadStartingContent::class)->handle();
    foreach (demoLeftovers() as $leftover) {
        expect(storedWebsiteText())->not->toContain($leftover);
    }
});

it('hides the people without a real name and keeps their rows for staff to fill in', function (string $mode): void {
    $school = startingSchool();
    app(LoadStartingContent::class)->handle();

    expect(WebsitePerson::query()->count())->toBe(12)
        ->and(WebsitePerson::query()->whereNull('name')->count())->toBe(10)
        ->and(WebsitePerson::query()->whereNotNull('name')->orderBy('name')->pluck('name')->all())->toBe(['James Senge Gattuso', 'Tshewang Choden Wangdi'])
        ->and(WebsitePerson::query()->whereNull('name')->pluck('role')->all())->toContain('Chairperson', 'Head of Early Years', 'Music & Movement Facilitator');
    ActsInSchool::none();

    http()->get(siteUrl($school, $mode, '/about'))->assertOk()
        ->assertSeeInOrder(['Our people', 'Management team', 'Tshewang Choden Wangdi', 'Principal', 'James Senge Gattuso', 'Artistic Director, The Academies'], false)
        ->assertDontSee('Board members')
        ->assertDontSee('Chairperson')
        ->assertDontSee('Head of Early Years')
        ->assertDontSee('Early Years Facilitator');
})->with('site modes');

it('leaves the missing fine-arts photo\'s card without a photo', function (string $mode): void {
    // A root holding the two academy photos the demo has; the fine-arts one is missing there, as in the demo.
    $root = sys_get_temp_dir().'/sms-starting-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($root.'/img/academies');
    copy(base_path('tests/Fixtures/website-photos/img/hero/hero-1.jpg'), $root.'/img/academies/sports.jpg');
    copy(base_path('tests/Fixtures/website-photos/img/hero/hero-1.jpg'), $root.'/img/academies/performing-arts.jpg');

    $school = startingSchool();
    try {
        app(LoadStartingContent::class)->handle($root);
    } finally {
        File::deleteDirectory($root);
    }

    foreach ([PageKey::Home, PageKey::Academics] as $key) {
        $cards = startingPage($key);
        expect(startingPhotoId($key, 'academies.cards.0.photo'))->not->toBeNull()
            ->and(startingPhotoId($key, 'academies.cards.1.photo'))->not->toBeNull()
            ->and(startingPhotoId($key, 'academies.cards.2.photo'))->toBeNull()
            ->and($cards->text('academies.cards.2.title'))->toBe('Fine Arts & Crafts');
    }
    ActsInSchool::none();

    $html = (string) http()->get(siteUrl($school, $mode, '/'))->assertOk()
        ->assertSeeInOrder(['role="img" aria-label="Sports"', '<h3>Sports</h3>', 'role="img" aria-label="Performing Arts"', '<h3>Performing Arts</h3>', '<h3>Fine Arts &amp; Crafts</h3>'], false)
        ->getContent();
    expect($html)->not->toContain('aria-label="Fine Arts &amp; Crafts"');
    http()->get(siteUrl($school, $mode, '/academics'))->assertOk()
        ->assertSee('<h3>Fine Arts &amp; Crafts</h3>', false)
        ->assertDontSee('aria-label="Fine Arts &amp; Crafts"', false);
})->with('site modes');

it('serves the home page after loading with the demo\'s text and photos', function (string $mode): void {
    $school = startingSchool();
    // Before the demo's first upcoming event, so the home column shows it.
    http()->travelTo(CarbonImmutable::parse('2026-11-15 10:00', 'Asia/Thimphu'));
    app(LoadStartingContent::class)->handle();
    ActsInSchool::none();
    $prefix = $mode === 'host' ? '' : '/site/'.$school->slug;

    $html = (string) http()->get(siteUrl($school, $mode, '/'))->assertOk()
        ->assertSee('<title>'.demoText('site.seo.title').'</title>', false)
        ->assertSeeInOrder([
            '<a class="brand" href="', '<img src="', '/480.jpg" alt="'.demoText('site.logo.alt').'">', demoText('site.name.line1').'<br><small>School</small>',
            '<section class="hero"', '/1600.jpg', demoText('home.hero.eyebrow'), '<h1>Locally rooted.<br>Globally competent.</h1>',
            'Place-based education that connects Bhutanese values with modern learning, where the classroom extends into our own valley.',
            '<a class="btn btn--white" href="'.$prefix.'/admissions#inquiry">Enrol your child</a>',
            '<div class="stat"><b>150+</b><span>Students</span></div>', '<div class="stat"><b>10+</b><span>Academy programs</span></div>',
            '"The youth comprise more than half of our total population.', 'Her Majesty Gyalyum Ashi Tseyring Pem Wangchuck <small>Founder</small>',
            'quote-portrait', 'Tshewang Choden Wangdi <small>Principal</small>',
            '<span class="eyebrow">'.demoText('home.why.eyebrow').'</span>', '<li><b>Real-world projects</b>: learning happens inside and outside the classroom, on themes students can touch.</li>',
            '<li><b>Learner agency</b>: facilitators guide the learning, so children feel in control of their education.</li>',
            '<h2>The Academies</h2>', '<h3>Sports</h3>', '<h3>Performing Arts</h3>', '<h3>Fine Arts &amp; Crafts</h3>',
            'Annual Sports Day', 'Place-Based Learning Showcase', 'Hiring: Mathematics facilitator',
            '<h2>Ready to give your child a locally rooted education?</h2>', 'Start admission',
            'Locally rooted. Globally competent.<br>YDF Campus, Thimphu, Bhutan', 'mailto:'.demoText('site.email'), demoText('site.facebook'),
            demoText('site.footer.copyright'),
        ], false)
        ->getContent();

    // The hero, the logo and the principal's portrait are the fixture photos; the founder's is not in the root.
    expect(substr_count($html, 'quote-portrait'))->toBe(1)
        ->and($html)->not->toContain("\u{2014}");
})->with('site modes');

it('loads the real photo set from website-demo/assets', function (): void {
    $root = base_path('../website-demo/assets');
    config(['sites.starting_photos' => $root]);
    $hashes = fn (): array => collect(File::allFiles($root))->mapWithKeys(fn (SplFileInfo $file): array => [$file->getPathname() => md5_file($file->getPathname())])->sort()->all();
    $before = $hashes();
    expect($before)->toHaveCount(40);

    startingSchool();
    Queue::fake();
    app(LoadStartingContent::class)->handle();

    // Every photo the content names that the demo has: 11 page photos (the fine-arts card twice missing), the
    // article's cover, 13 past-event photos, 18 album photos and the principal's portrait on Our People.
    expect(WebsitePhoto::query()->count())->toBe(44)
        ->and(WebsitePhoto::query()->whereNotNull('event_id')->count())->toBe(13)
        ->and(WebsitePhoto::query()->whereNotNull('album_id')->count())->toBe(18)
        ->and(WebsitePost::query()->whereNotNull('cover_photo_id')->count())->toBe(1)
        ->and(WebsitePerson::query()->whereNotNull('photo_id')->count())->toBe(1)
        ->and(startingPhotoId(PageKey::Home, 'quotes.0.portrait'))->not->toBeNull()
        ->and(startingPhotoId(PageKey::Home, 'academies.cards.2.photo'))->toBeNull();
    Queue::assertPushed(WritePhotoRenditions::class, 44);

    // Read, never moved or changed.
    expect($hashes())->toBe($before);
});

it('fetches every public page after loading and finds no em dash and no banned word in the rendered HTML', function (string $mode): void {
    // A root with a photo for the gallery, a past event and the article too, so their photo markup (link labels,
    // lightbox) is rendered; the clock before the demo's first upcoming event, so the upcoming rows are too.
    $root = sys_get_temp_dir().'/sms-starting-'.bin2hex(random_bytes(4));
    File::copyDirectory(base_path('tests/Fixtures/website-photos'), $root);
    foreach (['img/gallery/campus/01.jpg', 'img/events/science-fair-2026/01.jpg', 'img/academies/sports.jpg'] as $path) {
        File::ensureDirectoryExists(dirname($root.'/'.$path));
        copy(base_path('tests/Fixtures/website-photos/img/hero/hero-1.jpg'), $root.'/'.$path);
    }
    http()->travelTo(CarbonImmutable::parse('2026-11-15 10:00', 'Asia/Thimphu'));
    $school = startingSchool();
    try {
        app(LoadStartingContent::class)->handle($root);
    } finally {
        File::deleteDirectory($root);
    }
    $paths = ['/', '/about', '/academics', '/admissions', '/events', '/news', '/news?kind=vacancy', '/gallery', '/contact', '/no-such-page'];
    foreach (WebsitePost::query()->get() as $post) {
        $paths[] = '/news/'.$post->slug;
    }
    foreach (WebsiteEvent::query()->get() as $event) {
        $paths[] = '/events/'.$event->slug;
    }
    ActsInSchool::none();

    expect($paths)->toHaveCount(10 + 8 + 13);
    foreach ($paths as $path) {
        $response = http()->get(siteUrl($school, $mode, $path));
        expect($response->status())->toBe($path === '/no-such-page' ? 404 : 200, $path);
        $html = (string) $response->getContent();
        if (in_array($path, ['/gallery', '/events'], true)) {
            expect($html)->toContain('album-item');
        }
        expect(ArchitectureRules::containsBannedWord($html))->toBeFalse($path);
        foreach (demoLeftovers() as $leftover) {
            expect(str_contains($html, $leftover))->toBeFalse("{$path} carries [{$leftover}]");
        }
    }
})->with('site modes');

it('loads every text with no photos when the photo root is missing', function (): void {
    startingSchool();
    Queue::fake();

    app(LoadStartingContent::class)->handle('/no/such/starting-photos');

    expect(WebsitePhoto::query()->count())->toBe(0)
        ->and(WebsitePage::query()->whereNotNull('published_at')->count())->toBe(9)
        ->and(WebsitePost::query()->where('status', 'published')->count())->toBe(8)
        ->and(WebsiteEvent::query()->where('status', 'published')->count())->toBe(13)
        ->and(WebsitePerson::query()->count())->toBe(12);
    Queue::assertNothingPushed();
});

it('keeps a page\'s saved draft and its photo, and fills the pages with nothing in them', function (): void {
    startingSchool();
    Queue::fake();
    app(EnsurePages::class)->handle();
    $home = WebsitePage::query()->where('key', PageKey::Home)->firstOrFail();
    app(SavePageDraft::class)->handle($home, ['hero' => ['headline' => 'Our own words', 'photo' => ['id' => null, 'alt' => 'Our hero', 'upload' => Website::jpeg('hero.jpg')]]]);
    $draft = $home->refresh()->draft;
    $photoId = data_get($draft, 'hero.photo.id');
    expect($photoId)->toBeString()
        ->and(app(WebsiteContent::class)->isEmpty())->toBeTrue();

    app(LoadStartingContent::class)->handle();

    $home->refresh();
    expect($home->draft)->toBe($draft)
        ->and($home->published_at)->toBeNull()
        ->and(WebsitePhoto::query()->whereKey($photoId)->exists())->toBeTrue()
        ->and(startingPage(PageKey::About)->text('head.title'))->toBe('A school built around the child')
        ->and(WebsitePage::query()->whereNotNull('published_at')->count())->toBe(8)
        ->and(WebsitePost::query()->count())->toBe(8);
});

it('switches another school\'s website on empty, offers it no starting content, and never emails its enquiries to the named school', function (): void {
    // School A is the one the starting content belongs to, and has it loaded. No Queue::fake here: it would swallow
    // the email notice below, and the test would prove nothing.
    $a = startingSchool(on: false);
    app(SwitchWebsiteOn::class)->handle();
    expect(WebsitePost::query()->count())->toBe(8);
    ActsInSchool::none();

    // School B's principal opens the start page: it says the website starts empty, and switching on loads nothing.
    $b = startingSchool(on: false, domain: 'riverside.test', named: false);
    expect(config('sites.starting_content_school'))->toBe($a->slug);
    Livewire::test(Start::class)->assertSee(__('website.start.intro_empty'))->assertDontSee(__('website.start.intro'))
        ->call('save')->assertHasNoErrors();
    expect(app(WebsiteContent::class)->isEmpty())->toBeTrue()
        ->and(WebsitePage::query()->whereNotNull('published_at')->count())->toBe(0)
        ->and(WebsitePost::query()->count())->toBe(0)
        ->and(WebsitePerson::query()->count())->toBe(0)
        ->and(WebsitePhoto::query()->count())->toBe(0);

    // On and empty: no load is offered, and one sent by hand is refused in words and loads nothing.
    Livewire::test(Start::class)->assertSee(__('website.start.on'))->assertSee(__('website.start.empty_intro'))
        ->assertDontSee(__('website.start.load'))->assertDontSee(__('website.start.load_intro'))
        ->call('load')->assertHasErrors(['formError' => __('website.start.not_offered')]);
    expect(fn () => app(LoadStartingContent::class)->handle())
        ->toThrow(fn (FieldError $e) => expect([$e->field, $e->messageKey])->toBe(['form', 'website.start.not_offered']));
    expect(app(WebsiteContent::class)->isEmpty())->toBeTrue();
    ActsInSchool::none();

    // An enquiry on B's site is kept in B, with no email notice at all (B has no site email yet): never to A's.
    Mail::fake();
    http()->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
        ->post(siteUrl($b, 'host', '/admissions/enquiry'), ['name' => 'Sonam Dema', 'reach' => 'sonam@example.test', 'child_name' => 'Karma Dema', 'grade' => 'Grade 1', 'message' => 'Is there a bus?'])
        ->assertRedirect();
    $pilotEmail = demoText('site.email', raw: true);
    Mail::assertNotSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo($pilotEmail));
    Mail::assertNothingSent();
    app(CurrentSchool::class)->run($b, function (): void {
        expect(WebsiteMessage::query()->sole()->noticed)->toBeFalse()
            ->and(NotificationDelivery::query()->where('type', 'website.new_message')->count())->toBe(0)
            ->and(app(PublicSite::class)->page(PageKey::Site)->text('email'))->toBe('');
    });
    http()->get(siteUrl($b, 'host', '/'))->assertOk()->assertDontSee($pilotEmail)->assertDontSee(demoText('site.footer.copyright'));
});

it('offers and loads the starting content to no school while none is named', function (): void {
    $school = startingSchool(on: false, named: false);
    // phpunit.xml forces the setting blank, so a developer's .env never names a school here.
    expect(config('sites.starting_content_school'))->toBeNull();
    foreach ([null, '', '  '] as $blank) {
        config(['sites.starting_content_school' => $blank]);
        expect(LoadStartingContent::isFor($school))->toBeFalse();
    }
    Queue::fake();

    Livewire::test(Start::class)->assertSee(__('website.start.intro_empty'));
    app(SwitchWebsiteOn::class)->handle();

    expect(app(WebsiteContent::class)->isEmpty())->toBeTrue();
    expect(fn () => app(LoadStartingContent::class)->handle())
        ->toThrow(fn (FieldError $e) => expect([$e->field, $e->messageKey])->toBe(['form', 'website.start.not_offered']));
    Queue::assertNothingPushed();
});

it('offers the starting content to the named school whatever the case its slug is typed in, and to no other school', function (): void {
    $school = startingSchool(on: false, named: false);
    $other = Website::school('riverside.test', on: false);
    config(['sites.starting_content_school' => ' '.strtoupper($school->slug).' ']);
    expect($school->slug)->toBe(strtolower($school->slug))
        ->and(LoadStartingContent::isFor($school))->toBeTrue()
        ->and(LoadStartingContent::isFor($other))->toBeFalse();
    config(['sites.starting_content_school' => ucfirst($school->slug)]);
    expect(LoadStartingContent::isFor($school))->toBeTrue();
    Queue::fake();

    Livewire::test(Start::class)->assertSee(__('website.start.intro'))->assertDontSee(__('website.start.intro_empty'));
    app(SwitchWebsiteOn::class)->handle();

    expect(WebsitePost::query()->count())->toBe(8);
    app(CurrentSchool::class)->run($other, function (): void {
        expect(WebsitePost::query()->count())->toBe(0);
    });
});

it('refuses to load the starting content while the website is off, never switched or switched off', function (): void {
    $school = startingSchool(on: false);
    Queue::fake();

    // Never switched: a load sent by hand from the start page is refused in words and loads nothing.
    Livewire::test(Start::class)->call('load')->assertHasErrors(['formError' => __('website.start.website_off')]);
    expect(fn () => app(LoadStartingContent::class)->handle())
        ->toThrow(fn (FieldError $e) => expect([$e->field, $e->messageKey])->toBe(['form', 'website.start.website_off']));

    // Switched on from Settings (empty) and off again by the school admin: still refused.
    ActsInSchool::none();
    ActsInSchool::setupAdmin($school);
    app(SwitchModule::class)->handle('website', true);
    app(SwitchModule::class)->handle('website', false);
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    expect(fn () => app(LoadStartingContent::class)->handle())
        ->toThrow(fn (FieldError $e) => expect([$e->field, $e->messageKey])->toBe(['form', 'website.start.website_off']));

    expect(app(WebsiteContent::class)->isEmpty())->toBeTrue()
        ->and(WebsitePost::query()->count())->toBe(0)
        ->and(WebsitePhoto::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});
