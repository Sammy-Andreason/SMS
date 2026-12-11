<?php

declare(strict_types=1);

use App\Modules\Website\Actions\PublishPage;
use App\Modules\Website\Actions\SavePageDraft;
use App\Modules\Website\Livewire\Events\Form as EventForm;
use App\Modules\Website\Livewire\Pages\Form as PageForm;
use App\Modules\Website\Livewire\Posts\Form as PostForm;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PageKey;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Dom\HTMLDocument;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * What the browser check against the frozen demo found (website plan W13), pinned where a test can hold it: the home
 * page's upcoming rows as the demo's (no type chips), a lone quote shown without the carousel, the refusal page in the
 * site's fonts, the staff forms' headings, the page form's chosen photos and its discard question, and the stylesheet
 * kept as the demo's with one marked block.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

/** A school with the website on and a principal of it signed in. */
function lookSchool(): School
{
    $school = Website::school('hillview.test');
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    return $school;
}

/**
 * Publishes $input as the current school's home page.
 *
 * @param  array<string, mixed>  $input
 */
function publishLookHome(array $input): void
{
    $page = WebsitePage::query()->where('key', PageKey::Home)->first() ?? WebsitePage::factory()->create(['key' => PageKey::Home]);
    app(SavePageDraft::class)->handle($page, $input);
    app(PublishPage::class)->handle($page->refresh());
}

/** @return array<string, mixed> a quote of the home page's list */
function lookQuote(string $text): array
{
    return ['text' => $text, 'name' => 'A Principal', 'title' => 'Principal', 'portrait' => ['id' => null, 'alt' => '', 'upload' => null]];
}

it('lists the home page\'s upcoming events as the demo does, with no type chips, and keeps them on the events page', function (string $mode): void {
    $school = lookSchool();
    WebsiteEvent::factory()->published()->create(['title' => 'Sports Day', 'slug' => 'sports-day', 'starts_on' => app(SchoolClock::class)->today()->addDays(3)->toDateString()]);
    ActsInSchool::none();

    $home = (string) http()->get(siteUrl($school, $mode, '/'))->assertOk()->assertSee('Sports Day')->getContent();
    preg_match('~<ul class="events">(.*?)</ul>~s', $home, $list);
    expect($list[1] ?? '')->toContain('<li class="event-row"')
        ->and($list[1] ?? '')->not->toContain('chip');

    http()->get(siteUrl($school, $mode, '/events'))->assertOk()
        ->assertSeeInOrder(['<ul class="events events--page" id="event-list">', 'Sports Day', '<span class="chip chip--school">'], false);
})->with('site modes');

it('shows a lone quote without the carousel, which would hide it, and two quotes as the carousel', function (string $mode): void {
    $school = lookSchool();
    publishLookHome(['quotes' => [lookQuote('The only quote.')]]);

    $one = (string) http()->get(siteUrl($school, $mode, '/'))->assertOk()
        ->assertSeeInOrder(['<div class="container quotes">', '<blockquote class="quote">', 'The only quote.'], false)
        ->getContent();
    expect($one)->not->toContain('data-carousel')
        ->and($one)->not->toContain('class="dots"');

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    publishLookHome(['quotes' => [lookQuote('The first quote.'), lookQuote('The second quote.')]]);
    http()->get(siteUrl($school, $mode, '/'))->assertOk()
        ->assertSeeInOrder(['<div class="container quotes" data-carousel>', 'The first quote.', 'The second quote.', '<div class="dots"'], false);
})->with('site modes');

it('shows the refusal page in the site\'s fonts, as every other page', function (string $mode): void {
    $school = Website::school('hillview.test');
    $closed = Website::school('quiet.test', on: false);

    foreach ([http()->get(siteUrl($closed, $mode, '/')), http()->get(siteUrl($school, $mode, '/'))] as $response) {
        $response->assertSee('https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans', false)
            ->assertSee('website-assets/css/styles.css', false);
    }
    http()->get(siteUrl($closed, $mode, '/'))->assertNotFound()->assertSee(__('website.public.refused.not_found'));
})->with('site modes');

it('heads the event and post forms with the page\'s heading, not the title being typed', function (): void {
    lookSchool();
    $event = WebsiteEvent::factory()->create(['title' => 'Science Fair']);
    $post = WebsitePost::factory()->create(['title' => 'Library opens']);

    $h1 = fn (string $html): string => trim((string) HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('h1')?->textContent);

    expect($h1(Livewire::test(EventForm::class)->html()))->toBe(__('website.events.add'))
        ->and($h1(Livewire::test(EventForm::class, ['event' => $event])->set('title', 'Changed')->html()))->toBe(__('website.events.edit', ['title' => 'Science Fair']))
        ->and($h1(Livewire::test(PostForm::class)->html()))->toBe(__('website.posts.add'))
        ->and($h1(Livewire::test(PostForm::class, ['post' => $post])->html()))->toBe(__('website.posts.edit', ['title' => 'Library opens']));
});

it('drops a chosen photo as null, so the browser clears its file input, when list items move, a photo is removed or the draft is saved', function (): void {
    lookSchool();
    $page = WebsitePage::factory()->create(['key' => PageKey::Home]);

    $form = Livewire::test(PageForm::class, ['page' => $page])
        ->set('content.quotes.0.text', 'First.')
        ->call('addItem', 'quotes')
        ->set('content.quotes.1.text', 'Second.')
        ->set('uploads.quotes_1_portrait', Website::jpeg('portrait.jpg'))
        ->set('uploads.why_photo', Website::jpeg('why.jpg'))
        ->call('moveItem', 'quotes', 1, 'up');
    expect($form->get('uploads'))->toHaveKey('quotes_1_portrait')
        ->and($form->get('uploads.quotes_1_portrait'))->toBeNull()
        ->and($form->get('uploads.why_photo'))->not->toBeNull();

    $form->call('removePhoto', 'why.photo');
    expect($form->get('uploads'))->toHaveKey('why_photo')
        ->and($form->get('uploads.why_photo'))->toBeNull();

    $form->set('uploads.hero_photo', Website::jpeg('hero.jpg'))->call('saveDraft')->assertHasNoErrors();
    expect($form->get('uploads'))->toHaveKey('hero_photo')
        ->and($form->get('uploads'))->each->toBeNull();
});

it('asks to discard the draft inside the page form, where Livewire shows it', function (): void {
    lookSchool();
    $page = WebsitePage::factory()->create(['key' => PageKey::Home]);
    app(SavePageDraft::class)->handle($page, ['hero' => ['headline' => 'A draft.']]);

    $html = Livewire::test(PageForm::class, ['page' => $page])->call('askDiscard')->html();
    $root = HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR)->body?->firstElementChild;

    expect($root?->querySelector('[role="alertdialog"]')?->textContent)->toContain(__('website.pages.discard_confirm'))
        ->and($root?->nextElementSibling)->toBeNull();
});

it('keeps the stylesheet the demo\'s, its contrast tokens as they are, with one marked block at its end', function (): void {
    $demo = (string) file_get_contents(base_path('../website-demo/css/styles.css'));
    $ours = (string) file_get_contents(public_path('website-assets/css/styles.css'));
    $marker = '/* ============ Added for the school website system';

    expect(str_starts_with($ours, $demo))->toBeTrue()
        ->and(trim(substr($ours, strlen($demo))))->toStartWith($marker)
        ->and(substr_count($ours, $marker))->toBe(1)
        ->and($demo)->toContain('--blue-ink: #0279A1')
        ->and($demo)->toContain('--ink-on-blue: #073B52')
        ->and(substr($ours, strlen($demo)))->not->toContain('--blue-ink:')
        ->and(substr($ours, strlen($demo)))->not->toContain('--ink-on-blue:');
});
