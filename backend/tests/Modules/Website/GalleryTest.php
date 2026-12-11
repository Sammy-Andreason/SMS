<?php

declare(strict_types=1);

use App\Modules\Website\Actions\DeleteAlbum;
use App\Modules\Website\Actions\ReorderAlbums;
use App\Modules\Website\Actions\ReorderPhotos;
use App\Modules\Website\Actions\RetryPublicPhoto;
use App\Modules\Website\Actions\SaveAlbum;
use App\Modules\Website\Actions\SetCoverPhoto;
use App\Modules\Website\Actions\UpdatePhoto;
use App\Modules\Website\Actions\UploadPhotos;
use App\Modules\Website\Jobs\WritePhotoRenditions;
use App\Modules\Website\Livewire\Gallery\Album as AlbumScreen;
use App\Modules\Website\Livewire\Gallery\Index as GalleryIndex;
use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\Photos\PhotoUrls;
use App\Modules\Website\Queries\PublicSite;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * The gallery (website plan W8): albums made, renamed, ordered and deleted on the staff side (a deleted album's photos
 * lose their rows and every public width; the stored originals stay), each with photos uploaded several at once,
 * ordered, a cover picked and captioned; the public gallery page showing every album with a public photo, in order,
 * each photo a link to its large copy for the lightbox; and each album's cover for the home page's mosaic.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

/** A school with the website on, and a principal of it (website.manage) signed in. */
function galleryEditor(string $domain = 'hillview.test'): School
{
    $school = Website::school($domain);
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    return $school;
}

/** @return list<WebsitePhoto> $count photos uploaded to $album in one go (published at once: albums have no draft) */
function albumPhotos(WebsiteAlbum $album, int $count): array
{
    $photos = app(UploadPhotos::class)->handle(array_map(fn (int $n): UploadedFile => Website::jpeg("photo-{$n}.jpg"), range(1, $count)), $album, null, '');

    return array_map(fn (WebsitePhoto $photo): WebsitePhoto => $photo->refresh(), $photos);
}

function albumRefusal(callable $callback): FieldError
{
    try {
        $callback();
    } catch (FieldError $e) {
        return $e;
    }

    throw new LogicException('Expected a FieldError.');
}

/** @return list<string> the audit actions of $subject's id, oldest first */
function albumAudit(string $subjectId): array
{
    return array_values(AuditEvent::query()->where('subject_id', $subjectId)->orderBy('created_at')->orderBy('id')->get()->map(fn (AuditEvent $audit): string => $audit->action)->all());
}

/** @return list<string> the album names in their order */
function albumOrder(): array
{
    return array_values(WebsiteAlbum::query()->orderBy('position')->get()->map(fn (WebsiteAlbum $album): string => $album->name)->all());
}

/**
 * The albums on a gallery page, in order, each [name, its "N photos" line].
 *
 * @return list<array{string, string}>
 */
function galleryAlbums(string $html): array
{
    preg_match_all('~<div class="album reveal" id="album-[^"]+">\s*<h2>([^<]*)<small>([^<]*)</small></h2>~', $html, $m, PREG_SET_ORDER);

    return array_map(fn (array $match): array => [html_entity_decode(trim($match[1])), trim($match[2])], $m);
}

/**
 * Each photo link of a gallery page, in order: [href, aria-label, title, the tile's background address].
 *
 * @return list<array{string, string, string, string}>
 */
function galleryLinks(string $html): array
{
    preg_match_all('~<a class="album-item" href="([^"]*)" aria-label="([^"]*)" title="([^"]*)"><span class="photo has-img" style="background-image:url\(\'([^\']*)\'\)"></span></a>~', $html, $m, PREG_SET_ORDER);

    return array_map(fn (array $match): array => [html_entity_decode($match[1]), html_entity_decode($match[2]), html_entity_decode($match[3]), html_entity_decode($match[4])], $m);
}

it('adds, renames, orders and deletes albums; deleting removes every public width of its photos', function (): void {
    galleryEditor();

    $campus = app(SaveAlbum::class)->handle(null, '  Campus life ');
    $clubs = app(SaveAlbum::class)->handle(null, 'Academies & clubs');
    $trips = app(SaveAlbum::class)->handle(null, 'Outdoor learning');
    expect([$campus->name, $campus->position, $clubs->position, $trips->position])->toBe(['Campus life', 1, 2, 3])
        ->and(albumOrder())->toBe(['Campus life', 'Academies & clubs', 'Outdoor learning']);

    // A name is required, and unique in the school; an album keeps its own name.
    expect(albumRefusal(fn () => app(SaveAlbum::class)->handle(null, '   '))->messageKey)->toBe('website.album.name_required');
    $taken = albumRefusal(fn () => app(SaveAlbum::class)->handle(null, 'Campus life'));
    expect([$taken->field, $taken->messageKey])->toBe(['name', 'website.album.name_taken'])
        ->and(albumRefusal(fn () => app(SaveAlbum::class)->handle($clubs, 'Campus life'))->messageKey)->toBe('website.album.name_taken')
        ->and(albumRefusal(fn () => app(SaveAlbum::class)->handle(null, str_repeat('a', SaveAlbum::MAX_NAME + 1)))->messageKey)->toBe('website.album.name_too_long');
    app(SaveAlbum::class)->handle($campus, 'Campus life');
    app(SaveAlbum::class)->handle($campus, 'Campus');
    expect($campus->refresh()->name)->toBe('Campus')
        ->and($campus->position)->toBe(1);

    // Another school may use the same name.
    ActsInSchool::none();
    galleryEditor('riverside.test');
    expect(app(SaveAlbum::class)->handle(null, 'Campus')->name)->toBe('Campus');
    ActsInSchool::none();
    $school = School::query()->where('website_domain', 'hillview.test')->sole();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    // Ordered as given; only the school's whole set of albums, each once.
    app(ReorderAlbums::class)->handle([$trips->id, $campus->id, $clubs->id]);
    expect(albumOrder())->toBe(['Outdoor learning', 'Campus', 'Academies & clubs']);
    foreach ([[$trips->id, $campus->id], [$trips->id, $campus->id, $clubs->id, $clubs->id], [$trips->id, $campus->id, (string) Str::uuid7()], []] as $wrong) {
        $refused = albumRefusal(fn () => app(ReorderAlbums::class)->handle($wrong));
        expect([$refused->field, $refused->messageKey])->toBe(['albums', 'website.album.reorder_mismatch']);
    }
    expect(albumOrder())->toBe(['Outdoor learning', 'Campus', 'Academies & clubs']);

    // Deleting an album deletes its photo rows and every public width of them; the stored originals stay.
    $photos = albumPhotos($clubs, 3);
    app(SetCoverPhoto::class)->handle($photos[1]);
    [$kept] = albumPhotos($campus, 1);
    foreach ($photos as $photo) {
        Website::publicDisk()->assertExists(Website::copies($photo));
    }
    $files = array_map(fn (WebsitePhoto $photo): StoredFile => StoredFile::query()->findOrFail($photo->file_id), $photos);

    app(DeleteAlbum::class)->handle($clubs);

    expect(WebsiteAlbum::query()->whereKey($clubs->id)->exists())->toBeFalse()
        ->and(WebsitePhoto::query()->whereIn('id', array_map(fn (WebsitePhoto $photo): string => $photo->id, $photos))->count())->toBe(0)
        ->and(albumOrder())->toBe(['Outdoor learning', 'Campus']);
    foreach ($photos as $photo) {
        Website::publicDisk()->assertMissing(Website::copies($photo));
        expect(albumAudit($photo->id))->toContain('website.photo.deleted');
    }
    foreach ($files as $file) {
        expect(StoredFile::query()->whereKey($file->id)->exists())->toBeTrue();
        Storage::disk(config()->string('files.disk'))->assertExists($file->path);
    }
    // Another album's photo is untouched.
    Website::publicDisk()->assertExists(Website::copies($kept));
    expect(albumAudit($clubs->id))->toBe(['website.album.created', 'website.album.updated', 'website.album.deleted'])
        ->and(albumAudit($campus->id))->toContain('website.album.updated');
});

it('leaves an album with no public photo off the public page', function (string $mode): void {
    $a = galleryEditor();
    $shown = app(SaveAlbum::class)->handle(null, 'Campus life');
    albumPhotos($shown, 1);
    app(SaveAlbum::class)->handle(null, 'Nothing yet');
    $waiting = app(SaveAlbum::class)->handle(null, 'Copies not written');
    // A photo whose public copies are not written yet (its job has not run) has no public address.
    WebsitePhoto::factory()->create(['album_id' => $waiting->id, 'alt' => 'Waiting']);
    $withdrawn = app(SaveAlbum::class)->handle(null, 'Withdrawn');
    [$photo] = albumPhotos($withdrawn, 1);
    $photo->forceFill(['public' => false, 'public_at' => null])->save();
    ActsInSchool::none();

    $page = (string) http()->get(siteUrl($a, $mode, '/gallery'))->assertOk()->getContent();

    expect(galleryAlbums($page))->toBe([['Campus life', '1 photo']])
        ->and($page)->not->toContain('Nothing yet')
        ->and($page)->not->toContain('Copies not written')
        ->and($page)->not->toContain('Withdrawn');

    $albums = app(CurrentSchool::class)->run($a, fn () => app(PublicSite::class)->albums());
    expect($albums->pluck('name')->all())->toBe(['Campus life']);
})->with('site modes');

it('shows each album with "N photos", its photos in order, and lightbox links to the 1600 copy', function (string $mode): void {
    $a = galleryEditor();
    $campus = app(SaveAlbum::class)->handle(null, 'Campus life');
    $clubs = app(SaveAlbum::class)->handle(null, 'Academies & clubs');
    [$first, $second, $third] = albumPhotos($campus, 3);
    [$only] = albumPhotos($clubs, 1);
    app(ReorderPhotos::class)->handle([$third->id, $first->id, $second->id]);
    // The cover leads the home page's mosaic, not the album: the album keeps the order its editor gave.
    app(SetCoverPhoto::class)->handle($second);
    app(ReorderAlbums::class)->handle([$clubs->id, $campus->id]);
    ActsInSchool::none();

    // Another school's album is never shown.
    $b = galleryEditor('riverside.test');
    albumPhotos(app(SaveAlbum::class)->handle(null, 'Riverside sports'), 1);
    ActsInSchool::none();

    $page = (string) http()->get(siteUrl($a, $mode, '/gallery'))->assertOk()->getContent();

    $urls = app(PhotoUrls::class);
    expect(galleryAlbums($page))->toBe([['Academies & clubs', '1 photo'], ['Campus life', '3 photos']])
        ->and(array_map(fn (array $link): string => $link[0], galleryLinks($page)))->toBe(array_map(
            fn (WebsitePhoto $photo): ?string => $urls->public($photo, 1600),
            [$only, $third, $first, $second],
        ))
        ->and(array_map(fn (array $link): string => $link[3], galleryLinks($page)))->toBe(array_map(
            fn (WebsitePhoto $photo): ?string => $urls->public($photo, 480),
            [$only, $third, $first, $second],
        ))
        // The demo's lightbox, which main.js opens on a click of a photo link.
        ->and($page)->toContain('<dialog class="lightbox" id="lightbox"')
        ->and($page)->not->toContain('Riverside sports')
        ->and($page)->not->toContain('data-label');
    expect($b->id)->not->toBe($a->id);
})->with('site modes');

it('labels each photo link "Album: photo n of N" and uses the caption, else the alt text', function (string $mode): void {
    $a = galleryEditor();
    $album = app(SaveAlbum::class)->handle(null, 'Sports & games');
    [$captioned, $described, $named] = albumPhotos($album, 3);
    app(UpdatePhoto::class)->handle($captioned, 'Runners on the track', 'The relay final');
    app(UpdatePhoto::class)->handle($described, 'Children on the field', null);
    // An alt text that only repeats the album's name (as the starting content's do) is not said twice.
    app(UpdatePhoto::class)->handle($named, ' sports & Games ', null);
    ActsInSchool::none();

    $page = (string) http()->get(siteUrl($a, $mode, '/gallery'))->assertOk()->getContent();

    expect(array_map(fn (array $link): array => [$link[1], $link[2]], galleryLinks($page)))->toBe([
        ['Sports & games: photo 1 of 3. The relay final', 'The relay final'],
        ['Sports & games: photo 2 of 3. Children on the field', 'Children on the field'],
        ['Sports & games: photo 3 of 3.', 'sports & Games'],
    ]);
})->with('site modes');

it('uses each album\'s cover for the home page mosaic', function (): void {
    $a = galleryEditor();
    $campus = app(SaveAlbum::class)->handle(null, 'Campus life');
    $clubs = app(SaveAlbum::class)->handle(null, 'Academies & clubs');
    $empty = app(SaveAlbum::class)->handle(null, 'Nothing yet');
    $trips = app(SaveAlbum::class)->handle(null, 'Outdoor learning');
    [, $cover] = albumPhotos($campus, 3);
    app(SetCoverPhoto::class)->handle($cover);
    // No cover chosen: the first by position stands in (W4 makes no photo a cover by itself).
    [$x, $y] = albumPhotos($clubs, 2);
    app(ReorderPhotos::class)->handle([$y->id, $x->id]);
    [$trip] = albumPhotos($trips, 1);
    // A cover whose copies are gone (withdrawn) gives way to the first public photo.
    [$hidden, $shown] = albumPhotos(app(SaveAlbum::class)->handle(null, 'Fifth'), 2);
    app(SetCoverPhoto::class)->handle($hidden);
    $hidden->forceFill(['public' => false, 'public_at' => null])->save();
    ActsInSchool::none();

    $covers = fn (int $count): array => app(CurrentSchool::class)->run($a, fn () => app(PublicSite::class)->albumCovers($count)->map(fn (WebsitePhoto $photo): array => [$photo->album?->name, $photo->id])->all());

    expect($covers(2))->toBe([['Campus life', $cover->id], ['Academies & clubs', $y->id]])
        // An album with no public photo is passed over.
        ->and($covers(4))->toBe([['Campus life', $cover->id], ['Academies & clubs', $y->id], ['Outdoor learning', $trip->id], ['Fifth', $shown->id]])
        ->and($empty->exists)->toBeTrue();
});

it('opens the gallery page itself in both address modes, current in the nav', function (string $mode): void {
    $a = Website::school('hillview.test');

    $page = (string) http()->get(siteUrl($a, $mode, '/gallery'))->assertOk()->getContent();

    $path = (string) parse_url(siteUrl($a, $mode, '/gallery'), PHP_URL_PATH);
    expect($page)->toMatch('~<a href="'.preg_quote($path, '~').'" class="active"\s+aria-current="page"\s*>'.__('website.public.nav.gallery').'</a>~')
        ->and($page)->toContain(__('website.public.gallery.none'))
        ->and($page)->toContain('<h1>'.e(__('website.public.gallery.heading', ['school' => $a->name])).'</h1>');

    // A school with the website off has no gallery.
    $off = Website::school('riverside.test', on: false);
    http()->get(siteUrl($off, $mode, '/gallery'))->assertNotFound();
})->with('site modes');

it('refuses every Action and screen to a role without website.manage', function (): void {
    $school = galleryEditor();
    $album = app(SaveAlbum::class)->handle(null, 'Campus life');
    [$photo] = albumPhotos($album, 1);
    ActsInSchool::none();
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    ActsInSchool::signedIn($school, $facilitator);

    foreach ([
        fn () => app(SaveAlbum::class)->handle(null, 'Another'),
        fn () => app(SaveAlbum::class)->handle($album, 'Renamed'),
        fn () => app(ReorderAlbums::class)->handle([$album->id]),
        fn () => app(DeleteAlbum::class)->handle($album),
        fn () => app(RetryPublicPhoto::class)->handle($photo),
    ] as $action) {
        expect($action)->toThrow(AuthorizationException::class);
    }

    Livewire::test(GalleryIndex::class)->assertForbidden();
    Livewire::test(AlbumScreen::class, ['album' => $album])->assertForbidden();
    foreach (["/s/{$school->slug}/website/gallery", "/s/{$school->slug}/website/gallery/{$album->id}"] as $path) {
        http()->actingAs($facilitator)->get('http://localhost'.$path)->assertForbidden();
    }
    expect(app(CurrentSchool::class)->run($school, fn () => [WebsiteAlbum::query()->whereKey($album->id)->value('name'), WebsitePhoto::query()->whereKey($photo->id)->exists()]))->toBe(['Campus life', true]);
});

it('keeps albums through the screens: the list adds, moves and deletes, the album screen renames and links to the site', function (): void {
    $school = galleryEditor();

    $added = Livewire::test(GalleryIndex::class)->set('name', 'Campus life')->call('save');
    $added->assertHasNoErrors();
    $campus = WebsiteAlbum::query()->sole();
    // A new album opens its own screen, where its photos are added.
    $added->assertRedirect(route('website.gallery.album', ['school' => $school, 'album' => $campus]));
    Livewire::test(GalleryIndex::class)->set('name', 'Campus life')->call('save')->assertHasErrors(['name']);
    Livewire::test(GalleryIndex::class)->set('name', 'Academies & clubs')->call('save')->assertHasNoErrors();
    $clubs = WebsiteAlbum::query()->where('name', 'Academies & clubs')->sole();

    $list = Livewire::test(GalleryIndex::class);
    $list->assertSeeInOrder(['Campus life', 'Academies & clubs']);
    $list->call('moveAlbum', $clubs->id, 'up')->assertHasNoErrors();
    expect(albumOrder())->toBe(['Academies & clubs', 'Campus life']);
    Livewire::test(GalleryIndex::class)->call('moveAlbum', $clubs->id, 'down');
    expect(albumOrder())->toBe(['Campus life', 'Academies & clubs']);

    // The album screen: renamed, photos uploaded, a cover picked; it links to the gallery on the site.
    $screen = Livewire::test(AlbumScreen::class, ['album' => $campus]);
    $screen->assertSee(__('website.gallery.view_on_site'));
    $screen->assertSee('http://hillview.test/gallery', false);
    $screen->set('name', 'Academies & clubs')->call('save')->assertHasErrors(['name']);
    $screen->set('name', 'Campus')->call('save')->assertHasNoErrors();
    $screen->set('photos', [Website::jpeg('a.jpg'), Website::jpeg('b.jpg')])->call('uploadPhotos')->assertHasNoErrors();
    expect($campus->refresh()->name)->toBe('Campus');
    [$a, $b] = $campus->photos()->orderBy('position')->get()->all();
    $screen->call('setCover', $b->id)->assertHasNoErrors();
    $screen->set("photoText.{$a->id}.caption", 'The front lawn')->call('savePhoto', $a->id)->assertHasNoErrors();
    $screen->call('movePhoto', $b->id, 'up')->assertHasNoErrors();
    expect([$a->refresh()->caption, $b->refresh()->is_cover, $b->position, $a->position])->toBe(['The front lawn', true, 1, 2]);
    // Another album's photo is not this screen's.
    [$other] = albumPhotos($clubs, 1);
    Livewire::test(AlbumScreen::class, ['album' => $campus])->call('setCover', $other->id)->assertNotFound();

    $screen->call('askDeletePhoto', $a->id);
    $screen->call('deletePhoto')->assertHasNoErrors();
    expect(WebsitePhoto::query()->whereKey($a->id)->exists())->toBeFalse();

    // Deleted from the list, once confirmed.
    $list = Livewire::test(GalleryIndex::class)->call('askDeleteAlbum', $campus->id);
    $list->assertSee(__('website.gallery.delete_confirm', ['name' => 'Campus']));
    $list->call('deleteAlbum')->assertHasNoErrors();
    expect(albumOrder())->toBe(['Academies & clubs'])
        ->and(WebsitePhoto::query()->whereKey($b->id)->exists())->toBeFalse();
});

it('refuses in the album\'s words to delete an album whose photo a post shows, and keeps everything', function (): void {
    galleryEditor();
    $album = app(SaveAlbum::class)->handle(null, 'Sports');
    [$photo] = albumPhotos($album, 1);
    // A post points at the album's photo (no screen does this today; W9 and W10 may): its foreign key refuses.
    $post = WebsitePost::factory()->create();
    DB::table('website_posts')->where('id', $post->id)->update(['cover_photo_id' => $photo->id]);

    $refused = albumRefusal(fn () => app(DeleteAlbum::class)->handle($album));

    expect([$refused->field, $refused->messageKey])->toBe(['album', 'website.album.photo_in_use'])
        ->and(__('website.album.photo_in_use'))->not->toBe('website.album.photo_in_use')
        ->and(WebsiteAlbum::query()->whereKey($album->id)->exists())->toBeTrue()
        ->and($photo->refresh()->public_at)->not->toBeNull();
    Website::publicDisk()->assertExists(Website::copies($photo));

    // The list shows it above the albums.
    Livewire::test(GalleryIndex::class)
        ->call('askDeleteAlbum', $album->id)
        ->call('deleteAlbum')
        ->assertSee(__('website.album.photo_in_use'))
        ->assertHasErrors(['albumError']);
});

it('marks a photo whose public copies were never written and writes them on "Try again"', function (): void {
    galleryEditor();
    $album = app(SaveAlbum::class)->handle(null, 'Sports day');
    // The queue worker is down: the upload queues the write, and it never runs.
    Queue::fake();
    [$missing, $written] = albumPhotos($album, 2);
    app()->call([new WritePhotoRenditions($written->id), 'handle']);
    expect([$missing->refresh()->public, $missing->public_at, $written->refresh()->public_at === null])->toBe([true, null, false]);

    // The album screen says which photo is not on the website yet, and offers to try again for that one only.
    $screen = Livewire::test(AlbumScreen::class, ['album' => $album]);
    $screen->assertSeeInOrder([__('website.photo_panel.not_on_site'), __('website.photo_panel.retry')]);
    expect(substr_count($screen->html(), __('website.photo_panel.not_on_site')))->toBe(1)
        ->and(substr_count($screen->html(), "retryPhoto('{$missing->id}')"))->toBe(1)
        ->and($screen->html())->not->toContain("retryPhoto('{$written->id}')");

    $screen->call('retryPhoto', $missing->id)->assertHasNoErrors();
    $screen->assertSee(__('website.photo_panel.retried'));
    $jobs = Queue::pushed(WritePhotoRenditions::class, fn (WritePhotoRenditions $job): bool => $job->photoId === $missing->id);
    expect($jobs)->toHaveCount(2);
    $retry = $jobs->last();
    assert($retry instanceof WritePhotoRenditions);
    app()->call([$retry, 'handle']);

    Website::publicDisk()->assertExists(Website::copies($missing));
    expect($missing->refresh()->public_at)->not->toBeNull();
    Livewire::test(AlbumScreen::class, ['album' => $album])->assertDontSee(__('website.photo_panel.not_on_site'))->assertDontSee(__('website.photo_panel.retry'));

    // A photo already on the website: trying again queues nothing.
    app(RetryPublicPhoto::class)->handle($missing);
    expect(Queue::pushed(WritePhotoRenditions::class, fn (WritePhotoRenditions $job): bool => $job->photoId === $missing->id))->toHaveCount(2);
});

/**
 * The SQL $callback runs, in order.
 *
 * @return list<string>
 */
function albumQueries(callable $callback): array
{
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $callback();

    return $queries;
}

/**
 * The index of the first of $queries that matches $pattern, or -1.
 *
 * @param  list<string>  $queries
 */
function firstQuery(array $queries, string $pattern): int
{
    foreach ($queries as $index => $sql) {
        if (preg_match($pattern, $sql) === 1) {
            return $index;
        }
    }

    return -1;
}

it('locks the album before reading its photos to delete, and before adding photos to it (review M2)', function (): void {
    // A photo added after a delete has read the album's photos would make the delete fail on its foreign key (a
    // server error): both lock the album's row first, so one waits for the other.
    galleryEditor();
    $album = app(SaveAlbum::class)->handle(null, 'Sports day');

    $upload = albumQueries(fn () => albumPhotos($album, 1));
    $lock = firstQuery($upload, '~^select .* from "website_albums" .* for update$~');
    expect($lock)->toBeGreaterThanOrEqual(0)
        ->and($lock)->toBeLessThan(firstQuery($upload, '~^insert into "website_photos"~'));

    $delete = albumQueries(fn () => app(DeleteAlbum::class)->handle($album));
    $lock = firstQuery($delete, '~^select .* from "website_albums" .* for update$~');
    expect($lock)->toBeGreaterThanOrEqual(0)
        ->and($lock)->toBeLessThan(firstQuery($delete, '~^select .* from "website_photos"~'))
        ->and(WebsiteAlbum::query()->whereKey($album->id)->exists())->toBeFalse();
});

it('shows a photo on the website by its small public copy in the panel, and reads the stored files in one query (review M7)', function (): void {
    galleryEditor();
    $album = app(SaveAlbum::class)->handle(null, 'Sports day');
    $photos = albumPhotos($album, 3);
    Queue::fake();
    // One more whose copies are not written yet: its thumbnail is the private original, through a signed link.
    [$waiting] = albumPhotos($album, 1);

    $queries = albumQueries(fn () => Livewire::test(AlbumScreen::class, ['album' => $album]));
    $html = Livewire::test(AlbumScreen::class, ['album' => $album])->html();

    foreach ($photos as $photo) {
        // The public copy, not a signed link to the original (whose address holds the file's id).
        expect($html)->toContain(e((string) app(PhotoUrls::class)->public($photo, 480)))
            ->and($html)->not->toContain($photo->file_id);
    }
    expect($html)->toContain($waiting->file_id)
        ->and(count(array_filter($queries, fn (string $sql): bool => preg_match('~^select .* from "files"~', $sql) === 1)))->toBeLessThanOrEqual(1);
});
