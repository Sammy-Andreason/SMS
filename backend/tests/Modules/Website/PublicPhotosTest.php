<?php

declare(strict_types=1);

use App\Modules\Website\Actions\DeletePhoto;
use App\Modules\Website\Actions\ReorderPhotos;
use App\Modules\Website\Actions\SetCoverPhoto;
use App\Modules\Website\Actions\UpdatePhoto;
use App\Modules\Website\Actions\UploadPhoto;
use App\Modules\Website\Actions\UploadPhotos;
use App\Modules\Website\Jobs\DeletePhotoRenditions;
use App\Modules\Website\Jobs\WritePhotoRenditions;
use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Photos\PhotoUrls;
use App\Modules\Website\Photos\PublicPhotos;
use App\Modules\Website\PublishStatus;
use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Files\PublicImages;
use App\Platform\Files\UploadRefused;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActsInSchool;
use Tests\Support\Pdf;
use Tests\Support\Website;

/**
 * Website photos (plan W4): the original stays private in `files`; a photo shown by a published item is copied,
 * resized, to the public disk by WritePhotoRenditions (the queue runs inline in tests, after the Action's commit), and
 * its copies are removed when it is withdrawn or deleted (Review Focus 5). Both disks are fresh fakes in every test.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

/** A school with the website on, and a principal of it (website.manage) signed in. */
function photoEditor(): School
{
    $school = Website::school();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    return $school;
}

/** A JPEG made by GD, uploaded as $name. */
function photoUpload(string $name = 'photo.jpg', int $width = 1200, int $height = 800): UploadedFile
{
    $image = imagecreatetruecolor(max(1, $width), max(1, $height));
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 3, 198, 246));
    ob_start();
    imagejpeg($image);

    return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
}

function photoDisk(): Filesystem
{
    return Storage::disk(config()->string('files.public_disk'));
}

/** @return list<string> the public paths of every width of $photo */
function photoCopies(WebsitePhoto $photo): array
{
    return array_map(fn (int $width): string => "schools/{$photo->school_id}/website/{$photo->id}/{$width}.{$photo->extension}", PublicImages::WIDTHS);
}

function photoRefusal(callable $callback): FieldError
{
    try {
        $callback();
    } catch (FieldError $e) {
        return $e;
    }

    throw new LogicException('Expected a FieldError.');
}

it('copies an album photo to the public area once uploaded', function (): void {
    photoEditor();
    $album = WebsiteAlbum::factory()->create(['name' => 'Sports Day']);

    [$photo] = app(UploadPhotos::class)->handle([photoUpload()], $album, null, '');

    $photo->refresh();
    expect($photo->public)->toBeTrue()
        ->and($photo->public_at)->not->toBeNull()
        ->and($photo->album_id)->toBe($album->id)
        ->and($photo->extension)->toBe('jpg');
    photoDisk()->assertExists(photoCopies($photo));
    expect(app(PhotoUrls::class)->public($photo, 960))->toEndWith("/website-media/schools/{$photo->school_id}/website/{$photo->id}/960.jpg");

    // The original is private, under the website module, and never on the public disk.
    $file = StoredFile::query()->findOrFail($photo->file_id);
    expect($file->path)->toStartWith("schools/{$photo->school_id}/website/")
        ->and($file->disk)->toBe(config('files.disk'));
    Storage::disk($file->disk)->assertExists($file->path);
    photoDisk()->assertMissing($file->path);
});

it('keeps a photo that was never published out of the public area, and gives preview a signed private link to it', function (): void {
    $school = photoEditor();

    $photo = app(UploadPhoto::class)->handle(photoUpload(), 'The hall');

    expect($photo->public)->toBeFalse()
        ->and($photo->public_at)->toBeNull()
        ->and($photo->alt)->toBe('The hall')
        ->and($photo->album_id)->toBeNull()
        ->and($photo->event_id)->toBeNull()
        ->and(photoDisk()->allFiles())->toBe([])
        ->and(app(PhotoUrls::class)->public($photo, 960))->toBeNull();

    $preview = app(PhotoUrls::class)->preview($photo);
    expect($preview)->toContain("/s/{$school->slug}/files/{$photo->file_id}", 'signature=', 'inline=1');
    expect((new SiteUrls(SiteContext::forPreview(app(CurrentSchool::class))))->photo($photo, 960))->toBe($preview)
        ->and((new SiteUrls(new SiteContext($school, SiteContext::HOST, false)))->photo($photo, 960))->toBeNull()
        ->and((new SiteUrls(new SiteContext($school, SiteContext::SLUG, false)))->photo(null, 960))->toBeNull();
});

it('deletes a photo, withdraws its copies and audits it as website.photo.deleted', function (): void {
    photoEditor();
    [$photo] = app(UploadPhotos::class)->handle([photoUpload()], WebsiteAlbum::factory()->create(), null, 'Relay race');
    $photo->refresh();
    $copies = photoCopies($photo);
    photoDisk()->assertExists($copies);

    app(DeletePhoto::class)->handle($photo);

    expect(WebsitePhoto::query()->whereKey($photo->id)->exists())->toBeFalse();
    photoDisk()->assertMissing($copies);
    // The stored original is never deleted (plan N6): its row and its object stay.
    $file = StoredFile::query()->findOrFail($photo->file_id);
    Storage::disk($file->disk)->assertExists($file->path);
    $event = AuditEvent::query()->where('action', 'website.photo.deleted')->where('subject_id', $photo->id)->sole();
    expect($event->before)->toMatchArray(['alt' => 'Relay race', 'file_id' => $photo->file_id]);
});

it('withdraw removes every width; delete removes every width', function (): void {
    photoEditor();
    $album = WebsiteAlbum::factory()->create();
    [$withdrawn, $deleted] = app(UploadPhotos::class)->handle([photoUpload('a.jpg'), photoUpload('b.jpg')], $album, null, '');
    $withdrawn->refresh();
    $deleted->refresh();
    photoDisk()->assertExists([...photoCopies($withdrawn), ...photoCopies($deleted)]);

    app(PublicPhotos::class)->withdraw($withdrawn);

    $withdrawn->refresh();
    expect($withdrawn->public)->toBeFalse()->and($withdrawn->public_at)->toBeNull();
    photoDisk()->assertMissing(photoCopies($withdrawn));
    photoDisk()->assertExists(photoCopies($deleted));

    app(DeletePhoto::class)->handle($deleted);

    photoDisk()->assertMissing(photoCopies($deleted));
    expect(photoDisk()->allFiles())->toBe([]);
});

it('writes nothing when the job runs after a withdraw', function (): void {
    photoEditor();
    $photo = app(UploadPhoto::class)->handle(photoUpload(), 'The hall');
    Queue::fake();

    app(PublicPhotos::class)->publish($photo);
    Queue::assertPushed(WritePhotoRenditions::class, fn (WritePhotoRenditions $job): bool => $job->photoId === $photo->id);
    app(PublicPhotos::class)->withdraw($photo);
    app()->call([new WritePhotoRenditions($photo->id), 'handle']);

    expect(photoDisk()->allFiles())->toBe([])
        ->and($photo->refresh()->public_at)->toBeNull();

    // Published again, the job writes the copies; run twice, it changes nothing more.
    app(PublicPhotos::class)->publish($photo);
    app()->call([new WritePhotoRenditions($photo->id), 'handle']);
    $writtenAt = $photo->refresh()->public_at;
    app()->call([new WritePhotoRenditions($photo->id), 'handle']);

    photoDisk()->assertExists(photoCopies($photo));
    expect($writtenAt)->not->toBeNull()
        ->and($photo->refresh()->public_at?->format('Y-m-d H:i:s.u'))->toBe($writtenAt?->format('Y-m-d H:i:s.u'))
        ->and(photoDisk()->allFiles())->toHaveCount(3);

    // A deleted photo's write job finds nothing to write; its delete job (queued, run here) removes the copies.
    app(DeletePhoto::class)->handle($photo);
    app()->call([new WritePhotoRenditions($photo->id), 'handle']);
    foreach (Queue::pushed(DeletePhotoRenditions::class) as $delete) {
        expect($delete)->toBeInstanceOf(DeletePhotoRenditions::class);
        assert($delete instanceof DeletePhotoRenditions);
        app()->call([$delete, 'handle']);
    }
    expect(photoDisk()->allFiles())->toBe([]);
});

it('caps an upload at 20 photos and refuses a file that is not a picture, in words', function (): void {
    photoEditor();
    $album = WebsiteAlbum::factory()->create();

    $tooMany = photoRefusal(fn () => app(UploadPhotos::class)->handle(array_map(fn (int $i): UploadedFile => photoUpload("p{$i}.jpg", 8, 8), range(1, 21)), $album, null, ''));
    expect([$tooMany->field, $tooMany->messageKey])->toBe(['photos', 'website.photos.too_many'])
        ->and($tooMany->message())->not->toBe($tooMany->messageKey);

    $pdf = photoRefusal(fn () => app(UploadPhotos::class)->handle([photoUpload('good.jpg', 8, 8), UploadedFile::fake()->createWithContent('notes.pdf', Pdf::bytes())], $album, null, ''));
    expect([$pdf->field, $pdf->messageKey])->toBe(['photos', 'files.not_an_image'])
        ->and($pdf->message())->toBe('Choose a JPEG, PNG or WebP photo.');

    $none = photoRefusal(fn () => app(UploadPhotos::class)->handle([], $album, null, ''));
    expect([$none->field, $none->messageKey])->toBe(['photos', 'website.photos.required']);

    // Twenty is allowed. The refused batches left no photo behind.
    expect(app(UploadPhotos::class)->handle(array_map(fn (int $i): UploadedFile => photoUpload("p{$i}.jpg", 8, 8), range(1, 20)), $album, null, ''))->toHaveCount(20)
        ->and(WebsitePhoto::query()->count())->toBe(20);
});

it('refuses a PDF named photo.jpg and writes no files row and no object', function (): void {
    photoEditor();

    $refused = photoRefusal(fn () => app(FileStore::class)->putImage(UploadedFile::fake()->createWithContent('photo.jpg', Pdf::bytes()), 'website'));

    expect($refused)->toBeInstanceOf(UploadRefused::class)
        ->and($refused->messageKey)->toBe('files.not_an_image')
        ->and(StoredFile::query()->count())->toBe(0)
        ->and(Storage::disk(config()->string('files.disk'))->allFiles())->toBe([])
        ->and(photoDisk()->allFiles())->toBe([]);

    $single = photoRefusal(fn () => app(UploadPhoto::class)->handle(UploadedFile::fake()->createWithContent('photo.jpg', Pdf::bytes()), 'Hall'));
    expect($single->messageKey)->toBe('files.not_an_image')
        ->and(WebsitePhoto::query()->count())->toBe(0);
});

it('builds a local public URL from the request\'s host, not APP_URL', function (): void {
    $school = photoEditor();
    [$photo] = app(UploadPhotos::class)->handle([photoUpload()], WebsiteAlbum::factory()->create(), null, '');
    $photo->refresh();

    $request = Request::create('http://hillview.test/gallery');
    app()->instance('request', $request);
    url()->setRequest($request);

    expect(config()->string('app.url'))->not->toContain('hillview.test')
        ->and(app(PhotoUrls::class)->public($photo, 480))->toBe("http://hillview.test/website-media/schools/{$school->id}/website/{$photo->id}/480.jpg")
        ->and((new SiteUrls(new SiteContext($school, SiteContext::HOST, false)))->photo($photo, 1600))->toBe("http://hillview.test/website-media/schools/{$school->id}/website/{$photo->id}/1600.jpg");
});

it('defaults a photo\'s alt text to the item\'s title', function (): void {
    photoEditor();
    $album = WebsiteAlbum::factory()->create(['name' => 'Sports Day']);
    $event = WebsiteEvent::factory()->create(['title' => 'Annual Concert']);

    [$fromAlbum] = app(UploadPhotos::class)->handle([photoUpload()], $album, null, '  ');
    [$fromEvent] = app(UploadPhotos::class)->handle([photoUpload()], null, $event, '');
    [$typed] = app(UploadPhotos::class)->handle([photoUpload()], $album, null, 'Children on the track');

    expect($fromAlbum->alt)->toBe('Sports Day')
        ->and($fromEvent->alt)->toBe('Annual Concert')
        ->and($typed->alt)->toBe('Children on the track');

    $blank = photoRefusal(fn () => app(UploadPhoto::class)->handle(photoUpload(), ' '));
    expect([$blank->field, $blank->messageKey])->toBe(['alt', 'website.photos.alt_required']);
});

it('publishes a photo added to a published event at once, and not one added to a draft', function (): void {
    photoEditor();
    $draft = WebsiteEvent::factory()->create();
    $published = WebsiteEvent::factory()->published()->create();

    [$inDraft] = app(UploadPhotos::class)->handle([photoUpload()], null, $draft, '');
    [$inPublished] = app(UploadPhotos::class)->handle([photoUpload()], null, $published, '');

    expect($draft->status)->toBe(PublishStatus::Draft)
        ->and($inDraft->refresh()->public)->toBeFalse()
        ->and($inPublished->refresh()->public_at)->not->toBeNull();
    photoDisk()->assertMissing(photoCopies($inDraft));
    photoDisk()->assertExists(photoCopies($inPublished));
});

it('gives photo addresses with no quote, parenthesis, backslash or space, in both site modes and in preview', function (string $mode): void {
    // The photo component puts the address in CSS url('...') inside a style attribute (W2 carry), where escaping
    // HTML does not help: only the system's own storage path may ever be there.
    $school = photoEditor();
    [$photo] = app(UploadPhotos::class)->handle([photoUpload("it's (a) \"photo\".jpg")], WebsiteAlbum::factory()->create(['name' => "Pema's (best) \"day\""]), null, '');
    $photo->refresh();

    $urls = new SiteUrls(match ($mode) {
        'preview' => SiteContext::forPreview(app(CurrentSchool::class)),
        'host' => new SiteContext($school, SiteContext::HOST, false),
        default => new SiteContext($school, SiteContext::SLUG, false),
    });

    foreach (PublicImages::WIDTHS as $width) {
        $address = $urls->photo($photo, $width);
        expect($address)->toBeString()
            ->and(preg_match('~^https?://[A-Za-z0-9.:-]+/[A-Za-z0-9/._?&=%-]+$~', (string) $address))->toBe(1);
    }
})->with(['host', 'slug', 'preview']);

it('updates a photo\'s alt text and caption, and refuses a blank alt', function (): void {
    photoEditor();
    $photo = app(UploadPhoto::class)->handle(photoUpload(), 'Hall');

    app(UpdatePhoto::class)->handle($photo, ' The new hall ', '  ');
    expect([$photo->refresh()->alt, $photo->caption])->toBe(['The new hall', null]);

    app(UpdatePhoto::class)->handle($photo, 'The new hall', 'Opened in March');
    expect($photo->refresh()->caption)->toBe('Opened in March');

    $blank = photoRefusal(fn () => app(UpdatePhoto::class)->handle($photo, '', null));
    expect([$blank->field, $blank->messageKey])->toBe(['alt', 'website.photos.alt_required']);
});

it('reorders one album\'s photos and sets one cover, refusing a list that is not exactly that album\'s', function (): void {
    photoEditor();
    $album = WebsiteAlbum::factory()->create();
    $other = WebsiteAlbum::factory()->create();
    [$a, $b, $c] = app(UploadPhotos::class)->handle([photoUpload('a.jpg', 8, 8), photoUpload('b.jpg', 8, 8), photoUpload('c.jpg', 8, 8)], $album, null, '');
    [$elsewhere] = app(UploadPhotos::class)->handle([photoUpload('d.jpg', 8, 8)], $other, null, '');
    expect([$a->position, $b->position, $c->position])->toBe([1, 2, 3]);

    app(ReorderPhotos::class)->handle([$c->id, $a->id, $b->id]);
    expect([$c->refresh()->position, $a->refresh()->position, $b->refresh()->position])->toBe([1, 2, 3]);

    foreach ([[$c->id, $a->id], [$c->id, $a->id, $b->id, $elsewhere->id], [$c->id, $a->id, $a->id, $b->id]] as $ids) {
        expect(photoRefusal(fn () => app(ReorderPhotos::class)->handle($ids))->messageKey)->toBe('website.photos.reorder_mismatch');
    }

    app(SetCoverPhoto::class)->handle($a);
    app(SetCoverPhoto::class)->handle($b);
    app(SetCoverPhoto::class)->handle($elsewhere);
    expect(WebsitePhoto::query()->where('is_cover', true)->pluck('id')->sort()->values()->all())->toBe(collect([$b->id, $elsewhere->id])->sort()->values()->all());

    $loose = app(UploadPhoto::class)->handle(photoUpload(), 'Hall');
    expect(photoRefusal(fn () => app(SetCoverPhoto::class)->handle($loose))->messageKey)->toBe('website.photos.not_in_item');
});

it('refuses every photo Action without website.manage', function (): void {
    $school = photoEditor();
    $album = WebsiteAlbum::factory()->create();
    $photo = app(UploadPhoto::class)->handle(photoUpload(), 'Hall');
    ActsInSchool::none();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));

    foreach ([
        fn () => app(UploadPhotos::class)->handle([photoUpload()], $album, null, ''),
        fn () => app(UploadPhoto::class)->handle(photoUpload(), 'Hall'),
        fn () => app(UpdatePhoto::class)->handle($photo, 'Hall', null),
        fn () => app(ReorderPhotos::class)->handle([$photo->id]),
        fn () => app(SetCoverPhoto::class)->handle($photo),
        fn () => app(DeletePhoto::class)->handle($photo),
    ] as $action) {
        expect($action)->toThrow(AuthorizationException::class);
    }
});

it('removes every width in a queued job that needs only the school and the paths, and runs twice harmlessly', function (): void {
    $school = photoEditor();
    [$photo] = app(UploadPhotos::class)->handle([photoUpload()], WebsiteAlbum::factory()->create(), null, '');
    $photo->refresh();
    $copies = photoCopies($photo);
    Queue::fake();

    app(DeletePhoto::class)->handle($photo);

    $jobs = Queue::pushed(DeletePhotoRenditions::class);
    expect($jobs)->toHaveCount(1);
    $job = $jobs->first();
    assert($job instanceof DeletePhotoRenditions);
    expect($job->schoolId)->toBe($school->id)
        ->and($job->photoId)->toBe($photo->id)
        ->and($job->paths)->toBe($copies)
        ->and($job->tries)->toBeGreaterThanOrEqual(3)
        ->and($job->backoff())->not->toBe([]);
    // Queued, not yet run: the row is gone, the copies wait for the job.
    expect(WebsitePhoto::query()->whereKey($photo->id)->exists())->toBeFalse();
    photoDisk()->assertExists($copies);

    app()->call([$job, 'handle']);
    photoDisk()->assertMissing($copies);
    // Run again (a retry after a partial delete, say): the objects are already gone, and that is success.
    app()->call([$job, 'handle']);
    expect(photoDisk()->allFiles())->toBe([]);
});

it('leaves the copies of a photo published again and written since the withdraw', function (): void {
    photoEditor();
    [$photo] = app(UploadPhotos::class)->handle([photoUpload()], WebsiteAlbum::factory()->create(), null, '');
    $photo->refresh();
    Queue::fake();
    app(PublicPhotos::class)->withdraw($photo);
    $job = Queue::pushed(DeletePhotoRenditions::class)->first();
    assert($job instanceof DeletePhotoRenditions);

    // Published again and its copies written before the delete job runs.
    app(PublicPhotos::class)->publish($photo);
    app()->call([new WritePhotoRenditions($photo->id), 'handle']);
    app()->call([$job, 'handle']);

    photoDisk()->assertExists(photoCopies($photo));
});

it('fails, to be retried, when the storage refuses the delete, and logs its last failure', function (): void {
    photoEditor();
    [$photo] = app(UploadPhotos::class)->handle([photoUpload()], WebsiteAlbum::factory()->create(), null, '');
    $photo->refresh();
    Queue::fake();
    app(DeletePhoto::class)->handle($photo);
    $job = Queue::pushed(DeletePhotoRenditions::class)->first();
    assert($job instanceof DeletePhotoRenditions);

    $refusing = Mockery::mock(Filesystem::class);
    $refusing->shouldReceive('delete')->andReturnFalse();
    Storage::set(config()->string('files.public_disk'), $refusing);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class);

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log;
    });
    $job->failed(new RuntimeException('The bucket timed out.'));
    $errors = array_values(array_filter($logged, fn (MessageLogged $log): bool => $log->level === 'error' && str_contains($log->message, 'public copies')));
    expect($errors)->toHaveCount(1)
        ->and($errors[0]->context['photo_id'] ?? null)->toBe($photo->id)
        ->and($errors[0]->context['paths'] ?? null)->toBe(photoCopies($photo));
});

it('queues nothing and keeps the copies when the delete or the withdraw is rolled back', function (): void {
    photoEditor();
    [$deleted, $withdrawn] = app(UploadPhotos::class)->handle([photoUpload('a.jpg'), photoUpload('b.jpg')], WebsiteAlbum::factory()->create(), null, '');
    $deleted->refresh();
    $withdrawn->refresh();

    foreach ([fn () => app(DeletePhoto::class)->handle($deleted), fn () => app(PublicPhotos::class)->withdraw($withdrawn)] as $change) {
        try {
            DB::transaction(function () use ($change): void {
                $change();

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }
    }

    // The queue runs inline here: had either job been queued, the copies would be gone.
    photoDisk()->assertExists([...photoCopies($deleted), ...photoCopies($withdrawn)]);
    expect(WebsitePhoto::query()->whereKey($deleted->id)->exists())->toBeTrue()
        ->and($withdrawn->refresh()->public_at)->not->toBeNull();
});

// Phase W1 end, minors W4-m1, m2, m4, m8 and m10.

it('reads the event\'s status from the database under a lock when photos are added, not from the caller\'s copy', function (): void {
    photoEditor();
    $event = WebsiteEvent::factory()->published()->create();
    $stalePublished = WebsiteEvent::query()->findOrFail($event->id);
    $event->status = PublishStatus::Draft;
    $event->published_at = null;
    $event->save();

    // The caller's copy still says published, but the event was unpublished meanwhile: the photo is not published.
    [$photo] = app(UploadPhotos::class)->handle([photoUpload()], null, $stalePublished, '');
    expect($photo->refresh()->public)->toBeFalse();
    photoDisk()->assertMissing(photoCopies($photo));

    // The other way round: published meanwhile, the photo goes public with it.
    $staleDraft = WebsiteEvent::query()->findOrFail($event->id);
    $event->status = PublishStatus::Published;
    $event->published_at = now()->toImmutable();
    $event->save();
    [$late] = app(UploadPhotos::class)->handle([photoUpload()], null, $staleDraft, '');
    expect($late->refresh()->public_at)->not->toBeNull();
});

it('refuses photos for neither an album nor an event', function (): void {
    photoEditor();

    expect(fn () => app(UploadPhotos::class)->handle([photoUpload()], null, null, 'Hall'))->toThrow(LogicException::class)
        ->and(WebsitePhoto::query()->count())->toBe(0);
});

it('refuses an over-long alt text as too long, not as missing', function (): void {
    photoEditor();
    $long = str_repeat('a', 256);
    $album = WebsiteAlbum::factory()->create();
    $photo = app(UploadPhoto::class)->handle(photoUpload(), 'Hall');

    foreach ([
        fn () => app(UploadPhotos::class)->handle([photoUpload()], $album, null, $long),
        fn () => app(UploadPhoto::class)->handle(photoUpload(), $long),
        fn () => app(UpdatePhoto::class)->handle($photo, $long, null),
    ] as $call) {
        $refused = photoRefusal($call);
        expect([$refused->field, $refused->messageKey])->toBe(['alt', 'website.photos.alt_too_long']);
    }
    expect(__('website.photos.alt_too_long'))->not->toBe('website.photos.alt_too_long');
});

it('retries writing the public copies with a backoff, and logs the last failure', function (): void {
    photoEditor();
    $job = new WritePhotoRenditions('a-photo-id');

    expect($job->tries)->toBe(WritePhotoRenditions::TRIES)
        ->and(WritePhotoRenditions::TRIES)->toBeGreaterThan(1)
        ->and($job->backoff())->toBe([10, 60, 300, 900]);

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log;
    });
    $job->failed(new RuntimeException('The bucket timed out.'));
    $errors = array_values(array_filter($logged, fn (MessageLogged $log): bool => $log->level === 'error' && str_contains($log->message, 'public copies')));
    expect($errors)->toHaveCount(1)
        ->and($errors[0]->context['photo_id'] ?? null)->toBe('a-photo-id');
});

it('refuses in words a cover chosen while another was made the cover in the same instant', function (): void {
    photoEditor();
    $album = WebsiteAlbum::factory()->create();
    [$a, $b] = app(UploadPhotos::class)->handle([photoUpload('a.jpg', 8, 8), photoUpload('b.jpg', 8, 8)], $album, null, '');
    // Another editor makes $b the cover after this one read the covers: the one-cover index refuses the save.
    WebsitePhoto::saving(function (WebsitePhoto $photo) use ($a, $b): void {
        if ($photo->id === $a->id && $photo->is_cover) {
            DB::table('website_photos')->where('id', $b->id)->update(['is_cover' => true]);
        }
    });

    $refused = photoRefusal(fn () => app(SetCoverPhoto::class)->handle($a));

    expect([$refused->field, $refused->messageKey])->toBe(['photo', 'website.photos.cover_changed'])
        ->and(WebsitePhoto::query()->where('is_cover', true)->count())->toBe(0);
});
