<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire\Events;

use App\Modules\Website\Actions\DeletePhoto;
use App\Modules\Website\Actions\ReorderPhotos;
use App\Modules\Website\Actions\SaveEvent;
use App\Modules\Website\Actions\SaveEventWriteUp;
use App\Modules\Website\Actions\SetCoverPhoto;
use App\Modules\Website\Actions\UpdatePhoto;
use App\Modules\Website\Actions\UploadPhotos;
use App\Modules\Website\EventType;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Photos\PhotoUrls;
use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use App\Modules\Website\WebsitePermission;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * `/website/events/new` and `/website/events/{event}/edit`: a website event (website plan W7): title, first and last
 * day, time (blank: all day), place, type and a short note, saved through SaveEvent (a new event then opens here, to
 * add its photos). Once saved, the photo panel (several photos uploaded at once, moved up or down, a cover picked,
 * each described and captioned, deleted with a confirm) and the write-up (the safe text format). A published event
 * stays published, so every change is live at once; the form links to it on the site and to its preview. Every write
 * re-checks website.manage first, and touches only this event's photos. Publish, Unpublish and Delete are on the list.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    /** Every method the screen writes through (ScreenPermissionsTest's form walk calls each with no arguments). */
    public const array SUBMITS = ['save', 'saveWriteUp', 'uploadPhotos', 'savePhoto', 'movePhoto', 'setCover', 'deletePhoto'];

    #[Locked]
    public ?string $recordId = null;

    public string $title = '';

    public string $startsOn = '';

    public string $endsOn = '';

    public string $startsAt = '';

    public string $place = '';

    public string $type = 'school';

    public string $note = '';

    public string $writeUp = '';

    /** @var array<int, mixed> the photos being chosen for upload */
    public array $photos = [];

    /** What the uploaded photos show (blank: the event's title). */
    public string $photoAlt = '';

    /** @var array<string, array{alt: string, caption: string}> each photo's description and caption, by its id */
    public array $photoText = [];

    /** Where a refusal about one photo (`photo|...`, `photos|...` from a reorder) shows, above the photo list. */
    public string $photoError = '';

    /** The photo whose delete is being confirmed. */
    #[Locked]
    public ?string $deletingPhotoId = null;

    public function mount(?WebsiteEvent $event = null): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);

        if ($event?->exists) {
            $this->recordId = $event->id;
            $this->title = $event->title;
            $this->startsOn = $event->starts_on->toDateString();
            $this->endsOn = $event->ends_on?->toDateString() ?? '';
            $this->startsAt = $event->starts_at === null ? '' : substr($event->starts_at, 0, 5);
            $this->place = $event->place ?? '';
            $this->type = $event->type->value;
            $this->note = $event->note ?? '';
            $this->writeUp = $event->write_up_source ?? '';
            foreach ($this->photosOf($event) as $photo) {
                $this->photoText[$photo->id] = ['alt' => $photo->alt, 'caption' => $photo->caption ?? ''];
            }
        }
    }

    public function save(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $event = $this->recordId === null ? null : $this->event();

        $saved = $this->handleFieldErrors(fn (): WebsiteEvent => app(SaveEvent::class)->handle($event, [
            'title' => $this->title,
            'starts_on' => $this->startsOn,
            'ends_on' => $this->endsOn,
            'starts_at' => $this->startsAt,
            'place' => $this->place,
            'type' => $this->type,
            'note' => $this->note,
        ]));

        if ($saved === null) {
            return;
        }
        if ($event === null) {
            // A new event opens its own page, where its photos and write-up are added.
            $this->finishSave(__('website.events.saved', ['title' => $saved->title]), 'website.events.edit', ['event' => $saved->id]);

            return;
        }
        $this->showSaved(__('website.events.saved', ['title' => $saved->title]));
    }

    public function saveWriteUp(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $event = $this->event();

        if ($this->attempt(fn () => app(SaveEventWriteUp::class)->handle($event, $this->writeUp))) {
            $this->showSaved(__('website.events.write_up_saved'));
        }
    }

    public function uploadPhotos(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $event = $this->event();
        $files = array_values(array_filter($this->photos, fn (mixed $file): bool => $file instanceof UploadedFile));

        $added = $this->handleFieldErrors(
            fn (): array => app(UploadPhotos::class)->handle($files, null, $event, $this->photoAlt),
            fields: ['alt' => 'photoAlt'],
        );

        if ($added !== null) {
            foreach ($added as $photo) {
                $this->photoText[$photo->id] = ['alt' => $photo->alt, 'caption' => ''];
            }
            $this->photos = [];
            $this->photoAlt = '';
            $this->showSaved(trans_choice('website.events.photos_added', count($added), ['count' => count($added)]));
        }
    }

    public function savePhoto(string $photoId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $photo = $this->photo($photoId);
        $text = $this->photoText[$photo->id] ?? ['alt' => '', 'caption' => ''];

        if ($this->attempt(fn () => app(UpdatePhoto::class)->handle($photo, $text['alt'], $text['caption']), "photoText.{$photo->id}.")) {
            $this->showSaved(__('website.events.photo_saved'));
        }
    }

    /** Moves a photo one place up or down ($direction `up` or `down`) among this event's photos. */
    public function movePhoto(string $photoId = '', string $direction = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $photo = $this->photo($photoId);

        $ids = array_values(array_map(fn (WebsitePhoto $each): string => $each->id, $this->photosOf($this->event(), byPosition: true)->all()));
        $at = array_search($photo->id, $ids, true);
        $to = match ($direction) {
            'up' => is_int($at) ? $at - 1 : -1,
            'down' => is_int($at) ? $at + 1 : -1,
            default => -1,
        };
        if (! is_int($at) || ! isset($ids[$to])) {
            return;
        }
        [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];

        $this->attempt(fn () => app(ReorderPhotos::class)->handle(array_values($ids)), fields: ['photos' => 'photoError']);
    }

    public function setCover(string $photoId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $photo = $this->photo($photoId);

        if ($this->attempt(fn () => app(SetCoverPhoto::class)->handle($photo), fields: ['photo' => 'photoError'])) {
            $this->showSaved(__('website.events.cover_set'));
        }
    }

    /** Asks to confirm the delete of one of this event's photos (deletePhoto() does it). */
    public function askDeletePhoto(string $photoId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $this->deletingPhotoId = $this->photo($photoId)->id;
    }

    public function cancelDeletePhoto(): void
    {
        $this->deletingPhotoId = null;
    }

    /** Deletes the photo asked about (askDeletePhoto): its public copies and its row; the stored original stays. */
    public function deletePhoto(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $photo = $this->photo($this->deletingPhotoId ?? '');
        $this->deletingPhotoId = null;

        if ($this->attempt(fn () => app(DeletePhoto::class)->handle($photo), fields: ['photo' => 'photoError'])) {
            unset($this->photoText[$photo->id]);
            $this->showSaved(__('website.events.photo_deleted'));
        }
    }

    private function event(): WebsiteEvent
    {
        abort_if($this->recordId === null, 404);

        return WebsiteEvent::query()->whereKey($this->recordId)->firstOrFail();
    }

    /** One of this event's photos (a photo of another event, or of none, is not found). */
    private function photo(string $photoId): WebsitePhoto
    {
        return WebsitePhoto::query()->where('event_id', $this->event()->id)->whereKey($photoId)->firstOrFail();
    }

    /** @return Collection<int, WebsitePhoto> the event's photos by position (else the cover first, as the site shows them) */
    private function photosOf(WebsiteEvent $event, bool $byPosition = false): Collection
    {
        return $event->photos()->unless($byPosition, fn ($query) => $query->orderByDesc('is_cover'))->orderBy('position')->orderBy('id')->get();
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $event = $this->recordId === null ? null : $this->event();
        $title = $event === null ? __('website.events.add') : __('website.events.edit', ['title' => $event->title]);
        $urls = app(PhotoUrls::class);

        return view('website::livewire.events.form', [
            'title' => $title,
            'types' => array_combine(array_column(EventType::cases(), 'value'), array_map(fn (EventType $type): string => $type->label(), EventType::cases())),
            // By position (the order Up and Down change), each with a short-lived private link for its thumbnail.
            'eventPhotos' => $event === null ? [] : $this->photosOf($event, byPosition: true)->map(fn (WebsitePhoto $photo): array => [
                'photo' => $photo,
                'url' => $urls->preview($photo),
            ])->all(),
            // The event on the site (its public address), once published; its preview, once saved.
            'siteUrl' => $event !== null && $event->isPublished() ? (new SiteUrls(SiteContext::forPreview(app(CurrentSchool::class))))->to('events.show', ['slug' => $event->slug]) : null,
            'previewUrl' => $event === null ? null : route('website.preview.event', ['school' => $school, 'event' => $event]),
            'backUrl' => route('website.events', ['school' => $school]),
        ])->title($title);
    }
}
