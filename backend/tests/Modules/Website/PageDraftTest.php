<?php

declare(strict_types=1);

use App\Modules\Website\Actions\DiscardPageDraft;
use App\Modules\Website\Actions\PublishPage;
use App\Modules\Website\Actions\SavePageDraft;
use App\Modules\Website\Livewire\Pages\Form as PageForm;
use App\Modules\Website\Livewire\Pages\Index as PageIndex;
use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PageKey;
use App\Modules\Website\Queries\WebsiteContent;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * A page's text has a draft and a published version (website plan W9): staff save drafts that only the preview shows,
 * publish them (live at once) or discard them. A page photo has public copies only while the published text shows
 * it (Review Focus 5: asserted on the public disk); a photo the page no longer holds loses its row, never its stored
 * original (N6).
 */
afterEach(function (): void {
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

/** A school with the website on, a principal of it signed in, and its home page's row. */
function draftEditor(string $domain = 'hillview.test'): WebsitePage
{
    $school = Website::school($domain);
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    return WebsitePage::factory()->create(['key' => PageKey::Home]);
}

/** The id the home page's hero photo box holds in $content. */
/** @param  array<mixed>|null  $content */
function heroPhotoId(?array $content): ?string
{
    $id = data_get($content, 'hero.photo.id');

    return is_string($id) ? $id : null;
}

it('saves a draft that the public never sees, and shows it in preview to website.manage only', function (string $mode): void {
    $page = draftEditor();
    $school = app(CurrentSchool::class)->require();
    $b = Website::school('riverside.test');
    $theirs = app(CurrentSchool::class)->run($b, fn (): WebsitePage => WebsitePage::factory()->create(['key' => PageKey::Home]));

    app(PublishPage::class)->handle(app(SavePageDraft::class)->handle($page, ['hero' => ['headline' => 'Published words']]));
    app(SavePageDraft::class)->handle($page->refresh(), ['hero' => ['headline' => 'Draft words']]);
    expect(data_get($page->refresh()->draft, 'hero.headline'))->toBe('Draft words')
        ->and(data_get($page->published, 'hero.headline'))->toBe('Published words');
    ActsInSchool::none();

    http()->get(siteUrl($school, $mode, '/'))->assertOk()->assertSee('Published words')->assertDontSee('Draft words');

    $preview = "http://localhost/s/{$school->slug}/website/preview/pages/{$page->id}";
    http()->actingAs(ActsInSchool::userWithRole($school, Role::Principal));
    http()->get($preview)->assertOk()
        ->assertSee('Draft words')
        ->assertDontSee('Published words')
        ->assertSee(__('website.preview.ribbon'))
        ->assertSee('<meta name="robots" content="noindex">', false);
    // The site's own preview shows the drafts too; another school's page is not found here.
    http()->get("http://localhost/s/{$school->slug}/website/preview")->assertOk()->assertSee('Draft words');
    http()->get("http://localhost/s/{$school->slug}/website/preview/pages/{$theirs->id}")->assertNotFound();

    http()->actingAs(ActsInSchool::userWithRole($school, Role::Facilitator));
    http()->get($preview)->assertForbidden();
})->with('site modes');

it('publishes the draft at once; a photo replaced in the draft keeps its copies on the public disk until then, then they are removed', function (): void {
    $page = draftEditor();
    $disk = Website::publicDisk();

    // A draft's photo is stored privately, with no public copies, its alt the section's heading.
    app(SavePageDraft::class)->handle($page, ['hero' => ['headline' => 'Locally rooted.', 'photo' => ['id' => null, 'alt' => '', 'upload' => Website::jpeg('hero.jpg')]]]);
    $first = WebsitePhoto::query()->findOrFail(heroPhotoId($page->refresh()->draft));
    expect($first->alt)->toBe('Locally rooted.')
        ->and(data_get($page->draft, 'hero.photo.alt'))->toBe('Locally rooted.')
        ->and($first->public)->toBeFalse()
        ->and($disk->allFiles())->toBe([]);

    app(PublishPage::class)->handle($page);
    expect($page->refresh()->draft)->toBeNull()
        ->and(heroPhotoId($page->published))->toBe($first->id)
        ->and($page->published_at)->not->toBeNull();
    $disk->assertExists(Website::copies($first));

    // Replaced in a draft: the published photo keeps its copies; the new one has none yet.
    app(SavePageDraft::class)->handle($page, ['hero' => ['headline' => 'Locally rooted.', 'photo' => ['id' => $first->id, 'alt' => 'The valley', 'upload' => Website::jpeg('new.jpg')]]]);
    $second = WebsitePhoto::query()->findOrFail(heroPhotoId($page->refresh()->draft));
    expect($second->id)->not->toBe($first->id)
        ->and($second->alt)->toBe('The valley');
    $disk->assertExists(Website::copies($first));
    $disk->assertMissing(Website::copies($second));

    // Published: the new photo's copies are written, the old one's removed and its row deleted.
    app(PublishPage::class)->handle($page);
    $disk->assertExists(Website::copies($second));
    $disk->assertMissing(Website::copies($first));
    expect(WebsitePhoto::query()->whereKey($first->id)->exists())->toBeFalse()
        ->and(StoredFile::query()->whereKey($first->file_id)->exists())->toBeTrue()
        ->and(AuditEvent::query()->where('subject_id', $page->id)->pluck('action')->unique()->sort()->values()->all())->toBe(['website.page.created', 'website.page.updated']);
});

it('discards a draft and deletes the photos uploaded only for it', function (): void {
    $page = draftEditor();
    $disk = Website::publicDisk();
    $page = publishedWithPhoto($page);
    $published = WebsitePhoto::query()->findOrFail(heroPhotoId($page->published));

    // A draft with a new photo, saved again with another: the first draft-only photo is deleted at once.
    app(SavePageDraft::class)->handle($page, ['hero' => ['photo' => ['id' => null, 'alt' => 'One', 'upload' => Website::jpeg('one.jpg')]]]);
    $one = WebsitePhoto::query()->findOrFail(heroPhotoId($page->refresh()->draft));
    app(SavePageDraft::class)->handle($page, ['hero' => ['photo' => ['id' => $one->id, 'alt' => 'Two', 'upload' => Website::jpeg('two.jpg')]]]);
    $two = WebsitePhoto::query()->findOrFail(heroPhotoId($page->refresh()->draft));
    expect(WebsitePhoto::query()->whereKey($one->id)->exists())->toBeFalse()
        ->and(WebsitePhoto::query()->whereKey($published->id)->exists())->toBeTrue();

    app(DiscardPageDraft::class)->handle($page);

    expect($page->refresh()->draft)->toBeNull()
        ->and(heroPhotoId($page->published))->toBe($published->id)
        ->and(WebsitePhoto::query()->whereKey($two->id)->exists())->toBeFalse()
        ->and(WebsitePhoto::query()->whereKey($published->id)->exists())->toBeTrue()
        ->and(StoredFile::query()->whereKey($two->file_id)->exists())->toBeTrue();
    // Nothing is withdrawn: the published photo keeps its copies.
    $disk->assertExists(Website::copies($published));
});

it('deletes the row of a page photo no longer referenced once published, and keeps its stored original', function (): void {
    $page = publishedWithPhoto(draftEditor());
    $disk = Website::publicDisk();
    $photo = WebsitePhoto::query()->findOrFail(heroPhotoId($page->published));

    // Taken off in a draft: still on the site until published.
    app(SavePageDraft::class)->handle($page, ['hero' => ['photo' => ['id' => null, 'alt' => '']]]);
    expect(WebsitePhoto::query()->whereKey($photo->id)->exists())->toBeTrue();
    $disk->assertExists(Website::copies($photo));

    app(PublishPage::class)->handle($page);

    expect(heroPhotoId($page->refresh()->published))->toBeNull()
        ->and(WebsitePhoto::query()->whereKey($photo->id)->exists())->toBeFalse()
        ->and(StoredFile::query()->whereKey($photo->file_id)->exists())->toBeTrue();
    $disk->assertMissing(Website::copies($photo));
});

it('refuses a photo id the page does not hold, so publishing or discarding never touches another item\'s photo', function (): void {
    $home = publishedWithPhoto(draftEditor());
    $homePhoto = heroPhotoId($home->published);
    $site = WebsitePage::factory()->create(['key' => PageKey::Site]);
    $album = WebsiteAlbum::query()->create(['name' => 'Campus', 'position' => 1]);
    $albumPhoto = WebsitePhoto::factory()->create(['album_id' => $album->id]);
    $loose = WebsitePhoto::factory()->create();

    // An album's photo is no page photo; a loose photo, or another page's, is not this page's.
    foreach ([$albumPhoto->id, $loose->id, $homePhoto] as $id) {
        $refused = draftRefusal(fn () => app(SavePageDraft::class)->handle($site, ['logo' => ['id' => $id, 'alt' => 'x']]));
        expect([$refused->field, $refused->messageKey])->toBe(['logo', 'website.pages.photo_unknown']);
    }
    expect($site->refresh()->draft)->toBeNull()
        ->and(WebsitePhoto::query()->whereKey([$albumPhoto->id, $loose->id, $homePhoto])->count())->toBe(3);
});

it('edits a page on its form: boxes, a photo in a list, save draft, publish, discard, and the pages list', function (): void {
    $page = draftEditor();
    $school = app(CurrentSchool::class)->require();

    // The list makes every page's row, with empty content, and links to each form.
    Livewire::test(PageIndex::class)->assertOk()->assertSee(__('website.pages.name.site'));
    expect(WebsitePage::query()->count())->toBe(count(PageKey::cases()));

    $form = Livewire::test(PageForm::class, ['page' => $page])->assertOk()
        ->assertDontSee(__('website.pages.view_on_site'))
        // A photo box says "Photo" once, as its heading; its file input says what to do.
        ->assertSee('Choose a photo')
        ->assertDontSeeHtml('<span>Photo </span>');
    $form->set('content.hero.headline', 'Locally rooted.')
        ->set('content.quotes.0.text', 'Education unlocks possibilities.')
        ->set('content.quotes.0.name', 'The principal')
        ->set('uploads.quotes_0_portrait', Website::jpeg('portrait.jpg'))
        ->call('addItem', 'quotes')
        ->set('content.quotes.1.text', 'A second quote.')
        ->call('saveDraft')
        ->assertHasNoErrors();
    $draft = $page->refresh()->draft;
    $portrait = WebsitePhoto::query()->whereKey(data_get($draft, 'quotes.0.portrait.id'))->firstOrFail();
    expect(data_get($draft, 'hero.headline'))->toBe('Locally rooted.')
        ->and(data_get($draft, 'quotes'))->toHaveCount(2)
        ->and($portrait->alt)->toBe('The principal')
        ->and($page->published_at)->toBeNull();

    // A refused box shows under its own field.
    $form->set('content.hero.primary.target', 'https://evil.test')->call('saveDraft')->assertHasErrors(['content.hero.primary.target']);
    $form->set('content.hero.primary.target', 'enquiry');

    $form->call('publish')->assertHasNoErrors();
    expect(data_get($page->refresh()->published, 'quotes.0.portrait.id'))->toBe($portrait->id)
        ->and($page->draft)->toBeNull();
    Website::publicDisk()->assertExists(Website::copies($portrait));
    Livewire::test(PageForm::class, ['page' => $page])->assertSee(__('website.pages.view_on_site'))->assertSee('href="http://hillview.test"', false);

    // A change saved as a draft, then discarded: the form shows the published text again.
    $form->call('removeItem', 'quotes', 1)->call('saveDraft')->assertHasNoErrors();
    expect(data_get($page->refresh()->draft, 'quotes'))->toHaveCount(1);
    $form->call('askDiscard');
    $form->call('discard')->assertHasNoErrors();
    $form->assertSet('content.quotes.1.text', 'A second quote.');
    expect($page->refresh()->draft)->toBeNull();

    // A facilitator may not open it.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));
    Livewire::test(PageForm::class, ['page' => $page])->assertForbidden();
});

it('says the school has no website content until a page is published or an item is added', function (): void {
    $page = draftEditor();
    $empty = fn (): bool => app(WebsiteContent::class)->isEmpty();

    // The empty rows the Pages list makes are not content; nor is a saved draft.
    Livewire::test(PageIndex::class)->assertOk();
    app(SavePageDraft::class)->handle($page, ['hero' => ['headline' => 'Draft']]);
    expect($empty())->toBeTrue();

    app(PublishPage::class)->handle($page);
    expect($empty())->toBeFalse();

    $other = Website::school('riverside.test');
    app(CurrentSchool::class)->run($other, function () use ($empty): void {
        expect($empty())->toBeTrue();
        WebsitePost::factory()->create();
        expect($empty())->toBeFalse();
    });
});

/** $page (the home page) published with a hero photo. */
function publishedWithPhoto(WebsitePage $page): WebsitePage
{
    app(SavePageDraft::class)->handle($page, ['hero' => ['headline' => 'Locally rooted.', 'photo' => ['id' => null, 'alt' => '', 'upload' => Website::jpeg('hero.jpg')]]]);
    app(PublishPage::class)->handle($page->refresh());

    return $page->refresh();
}

/** The FieldError $callback throws. */
function draftRefusal(callable $callback): FieldError
{
    try {
        $callback();
    } catch (FieldError $e) {
        return $e;
    }

    throw new LogicException('Expected a FieldError.');
}
