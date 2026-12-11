<?php

declare(strict_types=1);

use App\Modules\Website\Actions\PublishPage;
use App\Modules\Website\Actions\SavePageDraft;
use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\PageKey;
use App\Modules\Website\Pages\Box;
use App\Modules\Website\Pages\PageContent;
use App\Modules\Website\Pages\PageSchema;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * Page text as filled-in boxes per section (website plan W9, Review Focus 1): each page's boxes and their kinds
 * (PageSchema), and what a box takes (PageContent::validated): a link typed outside the safe text format (the
 * Facebook link, a button's target, the map's place) can never carry a script or another scheme.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

/** A school with the website on, and a principal of it (website.manage) signed in. */
function pageEditor(string $domain = 'hillview.test'): School
{
    $school = Website::school($domain);
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    return $school;
}

/** The FieldError $callback throws. */
function pageRefusal(callable $callback): FieldError
{
    try {
        $callback();
    } catch (FieldError $e) {
        return $e;
    }

    throw new LogicException('Expected a FieldError.');
}

/**
 * Publishes $input as the page $key of the current school (its row made when missing), through the Actions.
 *
 * @param  array<string, mixed>  $input
 */
function publishPageText(PageKey $key, array $input): WebsitePage
{
    $page = WebsitePage::query()->where('key', $key)->first() ?? WebsitePage::factory()->create(['key' => $key]);
    $page = app(SavePageDraft::class)->handle($page, $input);
    app(PublishPage::class)->handle($page);

    return $page->refresh();
}

it('refuses a javascript:, data: or other non-https link in the Facebook box, in words', function (): void {
    pageEditor();

    foreach ([
        'javascript:alert(1)',
        'JAVASCRIPT:alert(1)',
        ' javascript:alert(1)',
        "java\tscript:alert(1)",
        'data:text/html,<script>alert(1)</script>',
        'vbscript:msgbox(1)',
        'http://www.facebook.com/hillview',
        'ftp://www.facebook.com/hillview',
        '//www.facebook.com/hillview',
        'www.facebook.com/hillview',
        'https:x',
        'https://',
        'https://user:secret@www.facebook.com/hillview',
        'https://www.face book.com/hillview',
        'https://www.facebook.com/a"onmouseover="alert(1)',
        "https://www.facebook.com/\x01",
        'https://www.facebook.com\\@evil.test',
        'https://www.facebook.com/'.str_repeat('a', 600),
    ] as $link) {
        $refused = pageRefusal(fn () => PageContent::validated(PageKey::Site, ['facebook' => $link]));

        expect([$refused->field, $refused->messageKey])->toBe(['facebook', 'website.pages.url_invalid'], $link)
            // In words: a sentence of its own, not the key.
            ->and($refused->message())->not->toBe('website.pages.url_invalid')->toContain('https://');
    }

    // An array or a number where the link goes is refused too.
    expect(pageRefusal(fn () => PageContent::validated(PageKey::Site, ['facebook' => ['https://x.test']]))->field)->toBe('facebook');

    // A plain https address is kept as typed (trimmed); blank is none.
    expect(data_get(PageContent::validated(PageKey::Site, ['facebook' => ' https://www.facebook.com/hillview ']), 'facebook'))->toBe('https://www.facebook.com/hillview')
        ->and(data_get(PageContent::validated(PageKey::Site, ['facebook' => 'HTTPS://www.facebook.com/hillview']), 'facebook'))->toBe('HTTPS://www.facebook.com/hillview')
        ->and(data_get(PageContent::validated(PageKey::Site, ['facebook' => '']), 'facebook'))->toBe('')
        ->and(data_get(PageContent::validated(PageKey::Site, []), 'facebook'))->toBe('');
});

it('takes a button target only from the fixed list, and links enquiry to admissions#inquiry in both address modes', function (string $mode): void {
    $school = pageEditor();

    foreach (['https://evil.test', 'javascript:alert(1)', '/admissions', 'admissions#inquiry', 'Enquiry', ' enquiry', 'staff'] as $target) {
        $refused = pageRefusal(fn () => PageContent::validated(PageKey::Home, ['hero' => ['primary' => ['label' => 'Enrol your child', 'target' => $target]]]));
        expect([$refused->field, $refused->messageKey])->toBe(['hero.primary.target', 'website.pages.target_invalid'], $target);
    }
    expect(array_keys(PageSchema::TARGETS))->toBe(['home', 'about', 'academics', 'academies', 'admissions', 'enquiry', 'events', 'news', 'gallery', 'contact']);

    publishPageText(PageKey::Home, ['hero' => [
        'headline' => 'Locally rooted.',
        'primary' => ['label' => 'Enrol your child', 'target' => 'enquiry'],
        'secondary' => ['label' => 'Explore academics', 'target' => 'academies'],
    ]]);
    ActsInSchool::none();

    $prefix = $mode === 'host' ? '' : '/site/'.$school->slug;
    http()->get(siteUrl($school, $mode, '/'))->assertOk()
        ->assertSee('<a class="btn btn--white" href="'.$prefix.'/admissions#inquiry">Enrol your child</a>', false)
        ->assertSee('<a class="btn btn--ghost" href="'.$prefix.'/academics#academies">Explore academics</a>', false);
})->with('site modes');

it('renders a two-line hero headline with a br and escapes markup typed in it', function (): void {
    $school = pageEditor();

    publishPageText(PageKey::Home, ['hero' => ['headline' => "Locally rooted.\r\nGlobally <b>competent</b>.<script>alert(1)</script>"]]);
    ActsInSchool::none();

    http()->get(siteUrl($school, 'host', '/'))->assertOk()
        ->assertSee('<h1>Locally rooted.<br>Globally &lt;b&gt;competent&lt;/b&gt;.&lt;script&gt;alert(1)&lt;/script&gt;</h1>', false)
        ->assertDontSee('<script>alert(1)', false);

    // Over 120 characters, the headline is refused in words.
    $refused = pageRefusal(fn () => PageContent::validated(PageKey::Home, ['hero' => ['headline' => str_repeat('a', 121)]]));
    expect([$refused->field, $refused->messageKey, $refused->message()])->toBe(['hero.headline', 'website.pages.too_long', __('website.pages.too_long', ['max' => '120'])]);
});

it('makes nine factory pages in one school without a clash', function (): void {
    $school = Website::school();

    $keys = app(CurrentSchool::class)->run($school, function (): array {
        WebsitePage::factory()->create();
        WebsitePage::factory()->count(8)->create();

        return WebsitePage::query()->get()->map(fn (WebsitePage $page): string => $page->key->value)->sort()->values()->all();
    });

    expect($keys)->toBe(collect(PageKey::cases())->map(fn (PageKey $key): string => $key->value)->sort()->values()->all());

    // Each with valid empty content; with no key left, a tenth is the school's row of the first page, as stored.
    app(CurrentSchool::class)->run($school, function (): void {
        foreach (WebsitePage::query()->get() as $page) {
            // The page's text with every box left blank, as validated() makes it.
            expect($page->published)->toEqual(PageContent::validated($page->key, []))
                ->and($page->draft)->toBeNull()
                ->and($page->published_at)->toBeNull();
        }
        $home = WebsitePage::query()->where('key', PageKey::Home)->sole();
        expect(WebsitePage::factory()->create()->id)->toBe($home->id)
            ->and(WebsitePage::query()->count())->toBe(count(PageKey::cases()));

        // A key named by the caller whose row exists is refused loudly: its attributes are never dropped.
        expect(fn () => WebsitePage::factory()->create(['key' => PageKey::Contact, 'published_at' => now()]))
            ->toThrow(LogicException::class, 'already has its contact page');
        expect(fn () => WebsitePage::factory()->make(['key' => PageKey::About]))
            ->toThrow(LogicException::class, 'already has its about page');
    });
});

it('keeps no factory state between factories: a page made but not saved reserves no key', function (): void {
    $school = Website::school();

    app(CurrentSchool::class)->run($school, function (): void {
        expect(WebsitePage::factory()->make()->key)->toBe(PageKey::Home)
            ->and(WebsitePage::factory()->create()->key)->toBe(PageKey::Home)
            ->and(WebsitePage::factory()->create()->key)->toBe(PageKey::About);

        // A named key with no row yet is made with every attribute given.
        $contact = WebsitePage::factory()->create(['key' => PageKey::Contact, 'published' => PageContent::validated(PageKey::Contact, ['heading' => 'Visit us']), 'published_at' => now()]);
        expect($contact->refresh()->isPublished())->toBeTrue()
            ->and(data_get($contact->published, 'heading'))->toBe('Visit us');
    });
});

it('builds the map embed from the place name and refuses a URL or markup typed as the place', function (string $mode): void {
    $school = pageEditor();

    foreach ([
        'https://www.google.com/maps/embed?pb=1',
        'maps.google.com/?q=Thimphu',
        '<iframe src=x>',
        'Thimphu" onload="alert(1)',
        "Thimphu\nBhutan",
        'Thimphu; drop',
        str_repeat('a', 201),
    ] as $place) {
        $refused = pageRefusal(fn () => PageContent::validated(PageKey::Contact, ['place' => $place]));
        expect([$refused->field, $refused->messageKey])->toBe(['place', 'website.pages.place_invalid'], $place);
    }

    // Letters of any script (Dzongkha's vowel signs, tsheg and shad included), digits, spaces and , . - ' & are a place.
    expect(data_get(PageContent::validated(PageKey::Contact, ['place' => 'ཐིམ་ཕུ།']), 'place'))->toBe('ཐིམ་ཕུ།');

    publishPageText(PageKey::Contact, ['place' => "Youth Development Fund, Thimphu, Bhutan's Arts & Crafts"]);
    ActsInSchool::none();

    http()->get(siteUrl($school, $mode, '/contact'))->assertOk()
        ->assertSee('src="https://www.google.com/maps?q=Youth+Development+Fund%2C+Thimphu%2C+Bhutan%27s+Arts+%26+Crafts&amp;output=embed"', false);
})->with('site modes');

it('refuses another school\'s photo id and an unknown box', function (): void {
    $b = Website::school('riverside.test');
    $theirs = app(CurrentSchool::class)->run($b, fn (): WebsitePhoto => WebsitePhoto::factory()->create());
    pageEditor();
    $album = WebsiteAlbum::query()->create(['name' => 'Campus', 'position' => 1]);
    $albumPhoto = WebsitePhoto::factory()->create(['album_id' => $album->id]);

    // Another school's photo is not found (RLS); an album's or an event's photo is not a page photo; nor is text.
    foreach ([$theirs->id, $albumPhoto->id, 'not-a-uuid', '00000000-0000-0000-0000-000000000000'] as $id) {
        $refused = pageRefusal(fn () => PageContent::validated(PageKey::Home, ['hero' => ['photo' => ['id' => $id, 'alt' => 'x']]]));
        expect([$refused->field, $refused->messageKey])->toBe(['hero.photo', 'website.pages.photo_unknown'], $id);
    }
    $refused = pageRefusal(fn () => PageContent::validated(PageKey::Home, ['quotes' => [['text' => 'x', 'name' => 'y', 'title' => '', 'portrait' => ['id' => $theirs->id, 'alt' => '']]]]));
    expect([$refused->field, $refused->messageKey])->toBe(['quotes.0.portrait', 'website.pages.photo_unknown']);

    // A box the page does not have, at any depth, in a photo box or a list item, is refused on its own path.
    foreach ([
        'script' => ['script' => 'x'],
        'hero.colour' => ['hero' => ['colour' => 'red']],
        'hero.photo.url' => ['hero' => ['photo' => ['id' => null, 'alt' => '', 'url' => 'https://evil.test/x.jpg']]],
        'stats.0.icon' => ['stats' => [['value' => '1', 'label' => 'a', 'icon' => 'x'], ['value' => '', 'label' => ''], ['value' => '', 'label' => ''], ['value' => '', 'label' => '']]],
        'story.text.html' => ['story' => ['text' => ['source' => 'x', 'html' => '<script>alert(1)</script>']]],
    ] as $path => $input) {
        $key = $path === 'story.text.html' ? PageKey::About : PageKey::Home;
        $refused = pageRefusal(fn () => PageContent::validated($key, $input));
        expect([$refused->field, $refused->messageKey])->toBe([$path, 'website.pages.unknown_box'], $path);
    }

    // A safe box takes its source only, and makes its HTML itself.
    expect(data_get(PageContent::validated(PageKey::About, ['story' => ['text' => "Our **story**.\n\n<script>alert(1)</script>"]]), 'story.text'))
        ->toBe(['source' => "Our **story**.\n\n<script>alert(1)</script>", 'html' => "<p>Our <strong>story</strong>.</p>\n<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>"]);
});

it('keeps list lengths to the schema (four stats, three cards, at most twenty FAQ items)', function (): void {
    pageEditor();
    $stat = ['value' => '150+', 'label' => 'Students'];
    $card = ['photo' => ['id' => null, 'alt' => ''], 'title' => 'Sports', 'line' => 'Play.'];
    $faq = ['question' => 'When?', 'answer' => 'In March.'];

    foreach ([
        [PageKey::Home, 'stats', array_fill(0, 3, $stat)],
        [PageKey::Home, 'stats', array_fill(0, 5, $stat)],
        [PageKey::Home, 'academies.cards', array_fill(0, 2, $card)],
        [PageKey::Home, 'quotes', []],
        [PageKey::Admissions, 'faq.items', array_fill(0, 21, $faq)],
    ] as [$key, $path, $items]) {
        $input = PageSchema::set([], $path, $items);
        $refused = pageRefusal(fn () => PageContent::validated($key, $input));
        expect([$refused->field, $refused->messageKey])->toBe([$path, 'website.pages.list_length'], $path.' '.count($items));
    }

    // A list item that is not a list of fields, or a list that is not a list, is refused on its path.
    expect(pageRefusal(fn () => PageContent::validated(PageKey::Home, ['stats' => ['a' => $stat, 'b' => $stat, 'c' => $stat, 'd' => $stat]]))->field)->toBe('stats')
        ->and(pageRefusal(fn () => PageContent::validated(PageKey::Home, ['stats' => [$stat, $stat, $stat, 'x']]))->field)->toBe('stats.3');

    $home = PageContent::validated(PageKey::Home, ['stats' => array_fill(0, 4, $stat), 'academies' => ['cards' => array_fill(0, 3, $card)]]);
    expect(data_get($home, 'stats'))->toHaveCount(4)
        ->and(data_get($home, 'academies.cards'))->toHaveCount(3)
        // Left out, a fixed-length list is its blank items; the quotes, one.
        ->and(data_get(PageContent::validated(PageKey::Home, []), 'stats'))->toBe(array_fill(0, 4, ['value' => '', 'label' => '']))
        ->and(data_get(PageContent::validated(PageKey::Home, []), 'quotes'))->toHaveCount(1)
        ->and(data_get(PageContent::validated(PageKey::Admissions, ['faq' => ['items' => array_fill(0, 20, $faq)]]), 'faq.items'))->toHaveCount(20)
        ->and(data_get(PageContent::validated(PageKey::Admissions, ['faq' => ['items' => []]]), 'faq.items'))->toBe([]);
});

it('gives every box of every page a label, and every page its search title and description', function (): void {
    /** @var array<string, string> $lang */
    $lang = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
    $missing = [];

    foreach (PageKey::cases() as $key) {
        $schema = PageSchema::for($key);
        expect($schema)->toHaveKeys(['seo.title', 'seo.description'])
            ->and($schema['seo.title']->max)->toBe(70)
            ->and($schema['seo.description']->max)->toBe(160);

        foreach ($schema as $path => $box) {
            $keys = [PageSchema::labelKey($path), PageSchema::sectionKey($path)];
            foreach ($box->kind === Box::LIST ? $box->fields : [] as $field => $_) {
                $keys[] = PageSchema::labelKey($path.'.'.$field);
            }
            foreach ($keys as $label) {
                if (! array_key_exists($label, $lang)) {
                    $missing[] = $label;
                }
            }
        }
        foreach ([$key->labelKey(), 'website.pages.about.'.$key->value] as $label) {
            if (! array_key_exists($label, $lang)) {
                $missing[] = $label;
            }
        }
    }

    expect(array_values(array_unique($missing)))->toBe([]);
});

it('refuses a box name with a dot in it, rather than drop what it carries', function (): void {
    pageEditor();

    // `hero.headline` as one key would read as the box at that path but is never stored there.
    foreach ([
        'hero.headline' => ['hero.headline' => 'Welcome'],
        'hero.primary.label' => ['hero' => ['primary.label' => 'Visit']],
        // A dotted key that holds boxes is refused too, not walked into.
        'hero.primary' => ['hero.primary' => ['label' => 'Visit']],
    ] as $path => $input) {
        $refused = pageRefusal(fn () => PageContent::validated(PageKey::Home, $input));
        expect([$refused->field, $refused->messageKey])->toBe([$path, 'website.pages.unknown_box'], $path);
    }
});

it('drops a NUL and other control characters from typed words, so they save without a server error', function (): void {
    pageEditor();

    $page = app(SavePageDraft::class)->handle(WebsitePage::factory()->create(['key' => PageKey::About]), [
        'story' => ['heading' => "Our\x00 story\x07", 'text' => "First\x00 line.\tTabbed.\n\nSecond\x1B line."],
    ]);

    $draft = $page->refresh()->draft;
    expect(data_get($draft, 'story.heading'))->toBe('Our story')
        ->and(data_get($draft, 'story.text.source'))->toBe("First line.\tTabbed.\n\nSecond line.")
        ->and(data_get($draft, 'story.text.html'))->toBe("<p>First line.\tTabbed.</p>\n<p>Second line.</p>");
});
