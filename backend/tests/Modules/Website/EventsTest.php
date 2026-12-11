<?php

declare(strict_types=1);

use App\Modules\Website\Actions\DeleteEvent;
use App\Modules\Website\Actions\PublishEvent;
use App\Modules\Website\Actions\ReorderPhotos;
use App\Modules\Website\Actions\RetryPublicPhoto;
use App\Modules\Website\Actions\SaveEvent;
use App\Modules\Website\Actions\SaveEventWriteUp;
use App\Modules\Website\Actions\SetCoverPhoto;
use App\Modules\Website\Actions\UnpublishEvent;
use App\Modules\Website\Actions\UploadPhotos;
use App\Modules\Website\EventType;
use App\Modules\Website\Livewire\Events\Form as EventForm;
use App\Modules\Website\Livewire\Events\Index as EventIndex;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\PublishStatus;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * Events on the staff side (website plan W7): saved as drafts, published (live at once, with their photos), unpublished
 * (their photos withdrawn) and deleted (their photos with them, the stored originals kept), each audited; photos
 * uploaded several at a time, ordered, a cover picked; a write-up in the safe text format.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

/** A school with the website on, and a principal of it (website.manage) signed in. */
function eventEditor(string $domain = 'hillview.test'): School
{
    $school = Website::school($domain);
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    return $school;
}

/**
 * SaveEvent's input: a one-day, all-day school event with $overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return array{title: string, starts_on: string, ends_on: ?string, starts_at: ?string, place: ?string, type: string, note: ?string}
 */
function eventInput(array $overrides = []): array
{
    /** @var array{title: string, starts_on: string, ends_on: ?string, starts_at: ?string, place: ?string, type: string, note: ?string} */
    return [
        'title' => 'Annual Sports Day',
        'starts_on' => '2027-03-10',
        'ends_on' => null,
        'starts_at' => null,
        'place' => 'School grounds',
        'type' => 'school',
        'note' => 'Families welcome.',
        ...$overrides,
    ];
}

function eventRefusal(callable $callback): FieldError
{
    try {
        $callback();
    } catch (FieldError $e) {
        return $e;
    }

    throw new LogicException('Expected a FieldError.');
}

/** @return list<string> the audit actions of $event, oldest first */
function eventAudit(WebsiteEvent $event): array
{
    return array_values(AuditEvent::query()->where('subject_id', $event->id)->orderBy('created_at')->orderBy('id')->get()->map(fn (AuditEvent $audit): string => $audit->action)->all());
}

/** @return list<WebsitePhoto> $count photos uploaded to $event in one go */
function eventPhotos(WebsiteEvent $event, int $count): array
{
    return app(UploadPhotos::class)->handle(array_map(fn (int $n): mixed => Website::jpeg("photo-{$n}.jpg"), range(1, $count)), null, $event, '');
}

it('saves, publishes, unpublishes and deletes an event, each audited', function (): void {
    eventEditor();

    $event = app(SaveEvent::class)->handle(null, eventInput(['starts_at' => '09:00', 'ends_on' => '2027-03-12']));

    expect($event->status)->toBe(PublishStatus::Draft)
        ->and($event->published_at)->toBeNull()
        ->and($event->slug)->toBe('annual-sports-day')
        ->and($event->type)->toBe(EventType::School)
        ->and($event->starts_on->toDateString())->toBe('2027-03-10')
        ->and($event->ends_on?->toDateString())->toBe('2027-03-12')
        ->and(substr((string) $event->refresh()->starts_at, 0, 5))->toBe('09:00')
        ->and([$event->place, $event->note])->toBe(['School grounds', 'Families welcome.']);

    app(PublishEvent::class)->handle($event);
    expect($event->refresh()->status)->toBe(PublishStatus::Published)
        ->and($event->published_at)->not->toBeNull();

    // Saving a published event keeps it published, and keeps its slug when the title changes.
    app(SaveEvent::class)->handle($event, eventInput(['title' => 'Sports Day 2027', 'starts_at' => '', 'ends_on' => '', 'place' => '', 'note' => '']));
    expect($event->refresh()->status)->toBe(PublishStatus::Published)
        ->and([$event->title, $event->slug, $event->starts_at, $event->ends_on, $event->place, $event->note])->toBe(['Sports Day 2027', 'annual-sports-day', null, null, null, null]);

    // An end on the start day is one day: stored as none.
    app(SaveEvent::class)->handle($event, eventInput(['title' => 'Sports Day 2027', 'ends_on' => '2027-03-10']));
    expect($event->refresh()->ends_on)->toBeNull();

    app(UnpublishEvent::class)->handle($event);
    expect($event->refresh()->status)->toBe(PublishStatus::Draft)
        ->and($event->published_at)->toBeNull();

    app(DeleteEvent::class)->handle($event);
    expect(WebsiteEvent::query()->whereKey($event->id)->exists())->toBeFalse()
        ->and(eventAudit($event))->toBe(['website.event.created', 'website.event.published', 'website.event.updated', 'website.event.updated', 'website.event.unpublished', 'website.event.deleted']);

    // Slugs as for posts: unique in the school, from the id when the title gives none.
    $first = app(SaveEvent::class)->handle(null, eventInput(['title' => 'Science fair']));
    $second = app(SaveEvent::class)->handle(null, eventInput(['title' => 'Science fair']));
    $dzongkha = app(SaveEvent::class)->handle(null, eventInput(['title' => 'རྒྱལ་ཡོངས་ཉིན་མོ།']));
    expect([$first->slug, $second->slug, $dzongkha->slug])->toBe(['science-fair', 'science-fair-2', 'event-'.substr($dzongkha->id, 0, 8)]);
});

it('refuses an end before the start and a time that is not HH:MM', function (): void {
    eventEditor();

    foreach ([
        [['ends_on' => '2027-03-09'], 'ends_on', 'website.events.ends_before_start'],
        [['ends_on' => '12/03/2027'], 'ends_on', 'website.events.ends_on_invalid'],
        [['starts_at' => '9am'], 'starts_at', 'website.events.starts_at_invalid'],
        [['starts_at' => '9:00'], 'starts_at', 'website.events.starts_at_invalid'],
        [['starts_at' => '24:00'], 'starts_at', 'website.events.starts_at_invalid'],
        [['starts_at' => '09:60'], 'starts_at', 'website.events.starts_at_invalid'],
        [['starts_at' => '09:00:00'], 'starts_at', 'website.events.starts_at_invalid'],
        [['starts_on' => ''], 'starts_on', 'website.events.starts_on_invalid'],
        [['starts_on' => '2027-02-30'], 'starts_on', 'website.events.starts_on_invalid'],
        [['title' => ' '], 'title', 'website.events.title_required'],
        [['title' => str_repeat('a', 151)], 'title', 'website.events.title_required'],
        [['type' => 'party'], 'type', 'website.events.type_invalid'],
        [['place' => str_repeat('a', 151)], 'place', 'website.events.place_too_long'],
        [['note' => str_repeat('a', 301)], 'note', 'website.events.note_too_long'],
    ] as [$overrides, $field, $key]) {
        $refused = eventRefusal(fn () => app(SaveEvent::class)->handle(null, eventInput($overrides)));
        expect([$refused->field, $refused->messageKey])->toBe([$field, $key])
            ->and($refused->message())->not->toBe($key);
    }
    expect(WebsiteEvent::query()->count())->toBe(0)
        ->and(app(SaveEvent::class)->handle(null, eventInput(['starts_at' => '23:59']))->starts_at)->toBe('23:59');

    // The write-up goes through the safe text format; blank takes it off.
    $event = WebsiteEvent::query()->sole();
    app(SaveEventWriteUp::class)->handle($event, "Our **team** won.\n\n<script>alert(1)</script>");
    expect($event->refresh()->write_up_html)->toContain('<strong>team</strong>', '&lt;script&gt;')
        ->and($event->write_up_html)->not->toContain('<script>');
    $tooLong = eventRefusal(fn () => app(SaveEventWriteUp::class)->handle($event, str_repeat('a', 20001)));
    expect([$tooLong->field, $tooLong->messageKey])->toBe(['write_up', 'website.events.write_up_invalid']);
    app(SaveEventWriteUp::class)->handle($event, '   ');
    expect([$event->refresh()->write_up_source, $event->write_up_html])->toBe([null, null]);
});

it('uploads several photos at once, reorders them and picks the cover', function (): void {
    eventEditor();
    $event = app(SaveEvent::class)->handle(null, eventInput());

    [$a, $b, $c] = eventPhotos($event, 3);
    expect([$a->position, $b->position, $c->position])->toBe([1, 2, 3])
        ->and([$a->alt, $a->event_id])->toBe(['Annual Sports Day', $event->id]);

    app(ReorderPhotos::class)->handle([$c->id, $a->id, $b->id]);
    app(SetCoverPhoto::class)->handle($b);
    app(SetCoverPhoto::class)->handle($a);

    expect($event->photos()->orderBy('position')->pluck('id')->all())->toBe([$c->id, $a->id, $b->id])
        ->and($event->photos()->where('is_cover', true)->pluck('id')->all())->toBe([$a->id]);

    // Through the form's photo panel: upload two more at once, move one, set a cover, describe one, delete one.
    $form = Livewire::test(EventForm::class, ['event' => $event])
        ->set('photos', [Website::jpeg('d.jpg'), Website::jpeg('e.jpg')])
        ->set('photoAlt', 'Children on the track')
        ->call('uploadPhotos');
    $form->assertHasNoErrors();
    [$d, $e] = $event->photos()->where('position', '>', 3)->orderBy('position')->get()->all();
    expect([$d->alt, $e->alt, $d->position, $e->position])->toBe(['Children on the track', 'Children on the track', 4, 5]);

    $form->call('movePhoto', $e->id, 'up');
    $form->call('setCover', $c->id);
    $form->set("photoText.{$c->id}.alt", 'The relay');
    $form->set("photoText.{$c->id}.caption", 'Grade 5 won the relay.');
    $form->call('savePhoto', $c->id);
    $form->call('askDeletePhoto', $b->id);
    $form->call('deletePhoto');
    $form->assertHasNoErrors();

    expect($event->photos()->orderBy('position')->pluck('id')->all())->toBe([$c->id, $a->id, $e->id, $d->id])
        ->and($event->photos()->where('is_cover', true)->pluck('id')->all())->toBe([$c->id])
        ->and([$c->refresh()->alt, $c->caption])->toBe(['The relay', 'Grade 5 won the relay.'])
        ->and(WebsitePhoto::query()->whereKey($b->id)->exists())->toBeFalse();

    // A photo of another event is not this form's to touch.
    $other = app(SaveEvent::class)->handle(null, eventInput(['title' => 'Other']));
    [$theirs] = eventPhotos($other, 1);
    Livewire::test(EventForm::class, ['event' => $event])->call('setCover', $theirs->id)->assertNotFound();
    expect($theirs->refresh()->is_cover)->toBeFalse();

    // More than 20 at once is refused in words on the upload.
    Livewire::test(EventForm::class, ['event' => $event])
        ->set('photos', array_map(fn (int $n): mixed => Website::jpeg("many-{$n}.jpg", 40, 30), range(1, 21)))
        ->call('uploadPhotos')
        ->assertHasErrors(['photos']);
});

it('publishes an event\'s photos with it and withdraws them when it is unpublished', function (): void {
    eventEditor();
    $disk = Website::publicDisk();
    $event = app(SaveEvent::class)->handle(null, eventInput());
    $photos = eventPhotos($event, 2);

    // A draft's photos are kept out of the public area.
    expect($disk->allFiles())->toBe([]);

    app(PublishEvent::class)->handle($event);
    foreach ($photos as $photo) {
        $disk->assertExists(Website::copies($photo));
        expect($photo->refresh()->public_at)->not->toBeNull();
    }

    app(UnpublishEvent::class)->handle($event);
    foreach ($photos as $photo) {
        $disk->assertMissing(Website::copies($photo));
        expect([$photo->refresh()->public, $photo->public_at])->toBe([false, null]);
    }
    expect($disk->allFiles())->toBe([]);

    // Published again, they are back.
    app(PublishEvent::class)->handle($event);
    foreach ($photos as $photo) {
        $disk->assertExists(Website::copies($photo));
    }
});

it('copies a photo uploaded to an already published event at once', function (): void {
    eventEditor();
    $event = app(SaveEvent::class)->handle(null, eventInput());
    app(PublishEvent::class)->handle($event);

    Livewire::test(EventForm::class, ['event' => $event])
        ->set('photos', [Website::jpeg('late.jpg')])
        ->call('uploadPhotos')
        ->assertHasNoErrors();

    $photo = $event->photos()->sole();
    expect($photo->public_at)->not->toBeNull();
    Website::publicDisk()->assertExists(Website::copies($photo));
});

it('deletes an event with its photo rows and every public width, and keeps the stored originals', function (): void {
    eventEditor();
    $event = app(SaveEvent::class)->handle(null, eventInput());
    $photos = eventPhotos($event, 3);
    app(SetCoverPhoto::class)->handle($photos[1]);
    app(PublishEvent::class)->handle($event);
    foreach ($photos as $photo) {
        Website::publicDisk()->assertExists(Website::copies($photo));
    }
    $files = array_map(fn (WebsitePhoto $photo): StoredFile => StoredFile::query()->findOrFail($photo->file_id), $photos);

    Livewire::test(EventIndex::class)->call('runRowAction', 'delete', $event->id)->assertHasNoErrors();

    expect(WebsiteEvent::query()->whereKey($event->id)->exists())->toBeFalse()
        ->and(WebsitePhoto::query()->whereIn('id', array_map(fn (WebsitePhoto $photo): string => $photo->id, $photos))->count())->toBe(0)
        ->and(Website::publicDisk()->allFiles())->toBe([]);
    foreach ($files as $file) {
        expect(StoredFile::query()->whereKey($file->id)->exists())->toBeTrue();
        Storage::disk(config()->string('files.disk'))->assertExists($file->path);
    }
    foreach ($photos as $photo) {
        expect(AuditEvent::query()->where('subject_id', $photo->id)->where('action', 'website.photo.deleted')->exists())->toBeTrue();
    }
    expect(eventAudit($event))->toContain('website.event.deleted');
});

it('refuses every Action and screen to a role without website.manage', function (): void {
    $school = eventEditor();
    $event = app(SaveEvent::class)->handle(null, eventInput());
    [$photo] = eventPhotos($event, 1);
    ActsInSchool::none();
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    ActsInSchool::signedIn($school, $facilitator);

    foreach ([
        fn () => app(SaveEvent::class)->handle(null, eventInput()),
        fn () => app(SaveEvent::class)->handle($event, eventInput()),
        fn () => app(PublishEvent::class)->handle($event),
        fn () => app(UnpublishEvent::class)->handle($event),
        fn () => app(DeleteEvent::class)->handle($event),
        fn () => app(SaveEventWriteUp::class)->handle($event, 'Words.'),
        fn () => app(RetryPublicPhoto::class)->handle($photo),
    ] as $action) {
        expect($action)->toThrow(AuthorizationException::class);
    }

    foreach (['publish', 'unpublish', 'delete'] as $action) {
        Livewire::test(EventIndex::class)->call('runRowAction', $action, $event->id)->assertForbidden();
    }
    Livewire::test(EventForm::class)->assertForbidden();
    Livewire::test(EventForm::class, ['event' => $event])->assertForbidden();
    foreach (["/s/{$school->slug}/website/events", "/s/{$school->slug}/website/events/new", "/s/{$school->slug}/website/events/{$event->id}/edit", "/s/{$school->slug}/website/preview/events/{$event->id}"] as $path) {
        http()->actingAs($facilitator)->get('http://localhost'.$path)->assertForbidden();
    }
    expect(app(CurrentSchool::class)->run($school, fn () => [WebsiteEvent::query()->whereKey($event->id)->value('status'), WebsitePhoto::query()->whereKey($photo->id)->exists()]))->toBe([PublishStatus::Draft, true]);
});

it('writes an event through the screens: the form saves, the list publishes, the form links to the site', function (): void {
    $school = eventEditor();

    $form = Livewire::test(EventForm::class)
        ->set('title', 'Science fair')
        ->set('startsOn', '2027-03-10')
        ->set('endsOn', '2027-03-11')
        ->set('startsAt', '10:00')
        ->set('place', 'The hall')
        ->set('type', 'academic')
        ->set('note', 'Projects by every grade.')
        ->call('save');
    $form->assertHasNoErrors();
    $event = WebsiteEvent::query()->sole();
    // A new event opens its own page, where its photos are added.
    $form->assertRedirect(route('website.events.edit', ['school' => $school, 'event' => $event]));
    expect([$event->type, $event->ends_on?->toDateString(), $event->status])->toBe([EventType::Academic, '2027-03-11', PublishStatus::Draft]);

    Livewire::test(EventForm::class)->set('title', 'Bad')->set('startsOn', '2027-03-10')->set('endsOn', '2027-03-01')->call('save')->assertHasErrors(['endsOn']);
    Livewire::test(EventForm::class, ['event' => $event])->set('writeUp', 'It went **well**.')->call('saveWriteUp')->assertHasNoErrors();
    expect($event->refresh()->write_up_html)->toContain('<strong>well</strong>');

    Livewire::test(EventIndex::class)->assertSee('Science fair')->call('runRowAction', 'publish', $event->id)->assertHasNoErrors();
    expect($event->refresh()->status)->toBe(PublishStatus::Published);
    Livewire::test(EventForm::class, ['event' => $event])->assertSee(__('website.events.view_on_site'))->assertSee('http://hillview.test/events/'.$event->slug, false);
    Livewire::test(EventIndex::class)->call('runRowAction', 'unpublish', $event->id);
    expect($event->refresh()->status)->toBe(PublishStatus::Draft);
    Livewire::test(EventForm::class, ['event' => $event])->assertDontSee(__('website.events.view_on_site'));
});

it('refuses in words, never with a 500, an event that loses a race for its slug', function (): void {
    eventEditor();
    $draft = app(SaveEvent::class)->handle(null, eventInput(['title' => 'Old title']));
    // Another editor saves an event with the same slug after this save chose it: the unique index refuses the save.
    $raced = false;
    WebsiteEvent::saving(function (WebsiteEvent $event) use (&$raced): void {
        if ($raced || $event->title !== 'Sports Day') {
            return;
        }
        $raced = true;
        WebsiteEvent::factory()->create(['title' => 'Rival', 'slug' => $event->slug]);
    });

    foreach ([null, $draft] as $saving) {
        $raced = false;
        $refused = eventRefusal(fn () => app(SaveEvent::class)->handle($saving, eventInput(['title' => 'Sports Day'])));
        expect([$refused->field, $refused->messageKey])->toBe(['title', 'website.events.slug_taken']);
    }
    expect(__('website.events.slug_taken'))->not->toBe('website.events.slug_taken')
        ->and(WebsiteEvent::query()->where('slug', 'sports-day')->exists())->toBeFalse()
        ->and($draft->refresh()->title)->toBe('Old title');

    $raced = true;
    expect(app(SaveEvent::class)->handle($draft->refresh(), eventInput(['title' => 'Sports Day']))->slug)->toBe('sports-day');
});

it('refuses in words to try again for a draft event\'s photo, which is not on the website', function (): void {
    eventEditor();
    $event = app(SaveEvent::class)->handle(null, eventInput());
    [$photo] = eventPhotos($event, 1);
    expect($photo->refresh()->public)->toBeFalse();

    $refused = eventRefusal(fn () => app(RetryPublicPhoto::class)->handle($photo));
    expect([$refused->field, $refused->messageKey])->toBe(['photo', 'website.photos.not_public'])
        ->and(__('website.photos.not_public'))->not->toBe('website.photos.not_public')
        ->and($photo->refresh()->public)->toBeFalse();
    expect(Website::publicDisk()->allFiles())->toBe([]);

    // The form shows no mark and no "Try again" for it, and refuses the call in words above the photos.
    $form = Livewire::test(EventForm::class, ['event' => $event]);
    $form->assertDontSee(__('website.photo_panel.not_on_site'))->assertDontSee(__('website.photo_panel.retry'));
    $form->call('retryPhoto', $photo->id)->assertHasErrors(['photoError']);
    $form->assertSee(__('website.photos.not_public'));
});

it('locks the event before reading its photos to delete (review M2)', function (): void {
    // A photo added after the delete has read the event's photos would make it fail on its foreign key: UploadPhotos
    // locks the event's row first, and so does the delete.
    eventEditor();
    $event = app(SaveEvent::class)->handle(null, eventInput());
    eventPhotos($event, 1);

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    app(DeleteEvent::class)->handle($event);

    $lock = array_key_first(array_filter($queries, fn (string $sql): bool => preg_match('~^select .* from "website_events" .* for update$~', $sql) === 1)) ?? PHP_INT_MAX;
    $photos = array_key_first(array_filter($queries, fn (string $sql): bool => preg_match('~^select .* from "website_photos"~', $sql) === 1)) ?? -1;
    expect($photos)->toBeGreaterThanOrEqual(0)
        ->and($lock)->toBeLessThan($photos)
        ->and(WebsiteEvent::query()->whereKey($event->id)->exists())->toBeFalse();
});

it('refuses an event longer than 366 days, which the calendar would walk day by day (review M5)', function (): void {
    eventEditor();

    foreach (['2028-03-10', '9999-12-31'] as $endsOn) {
        $refused = eventRefusal(fn () => app(SaveEvent::class)->handle(null, eventInput(['ends_on' => $endsOn])));
        expect([$refused->field, $refused->messageKey])->toBe(['ends_on', 'website.events.too_long'])
            ->and($refused->message())->not->toBe('website.events.too_long');
    }
    expect(SaveEvent::MAX_DAYS)->toBe(366)
        ->and(WebsiteEvent::query()->count())->toBe(0)
        // 2027-03-10 to 2028-03-09: 366 days, 2028 being a leap year.
        ->and(app(SaveEvent::class)->handle(null, eventInput(['ends_on' => '2028-03-09']))->ends_on?->toDateString())->toBe('2028-03-09');
});
