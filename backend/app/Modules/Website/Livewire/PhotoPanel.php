<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire;

use App\Modules\Website\Actions\DeletePhoto;
use App\Modules\Website\Actions\ReorderPhotos;
use App\Modules\Website\Actions\RetryPublicPhoto;
use App\Modules\Website\Actions\SetCoverPhoto;
use App\Modules\Website\Actions\UpdatePhoto;
use App\Modules\Website\Actions\UploadPhotos;
use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Photos\PhotoUrls;
use App\Modules\Website\WebsitePermission;
use App\Platform\Files\PublicImages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Livewire\Attributes\Locked;

/**
 * The photo panel of an album's screen and an event's form (website plan W7, W8; views/livewire/photo-panel): several
 * photos uploaded at once, each described and captioned, moved up or down, made the cover, or deleted once confirmed;
 * a photo that should be on the website and is not (its copies were never written) is marked, with "Try again".
 * Every method re-checks website.manage first and finds a photo only among the owner's own (photoOwner()): a photo of
 * another album or event, or of none, is not found. For a component using HandlesFieldErrors, RequiresPermission and
 * WithFileUploads; its SUBMITS list names uploadPhotos, savePhoto, movePhoto, setCover, retryPhoto and deletePhoto.
 */
trait PhotoPanel
{
    /** @var array<int, mixed> the photos being chosen for upload */
    public array $photos = [];

    /** What the uploaded photos show (blank: the album's name or the event's title). */
    public string $photoAlt = '';

    /** @var array<string, array{alt: string, caption: string}> each photo's description and caption, by its id */
    public array $photoText = [];

    /** Where a refusal about one photo (`photo|...`, `photos|...` from a reorder) shows, above the photo list. */
    public string $photoError = '';

    /** The photo whose delete is being confirmed. */
    #[Locked]
    public ?string $deletingPhotoId = null;

    /** The album or event whose photos the panel keeps, as stored now. */
    abstract private function photoOwner(): WebsiteAlbum|WebsiteEvent;

    public function uploadPhotos(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $owner = $this->photoOwner();
        $files = array_values(array_filter($this->photos, fn (mixed $file): bool => $file instanceof UploadedFile));

        $added = $this->handleFieldErrors(
            fn (): array => app(UploadPhotos::class)->handle(
                $files,
                $owner instanceof WebsiteAlbum ? $owner : null,
                $owner instanceof WebsiteEvent ? $owner : null,
                $this->photoAlt,
            ),
            fields: ['alt' => 'photoAlt'],
        );

        if ($added !== null) {
            foreach ($added as $photo) {
                $this->photoText[$photo->id] = ['alt' => $photo->alt, 'caption' => ''];
            }
            $this->photos = [];
            $this->photoAlt = '';
            $this->showSaved(trans_choice('website.photo_panel.added', count($added), ['count' => count($added)]));
        }
    }

    public function savePhoto(string $photoId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $photo = $this->panelPhoto($photoId);
        $text = $this->photoText[$photo->id] ?? ['alt' => '', 'caption' => ''];

        if ($this->attempt(fn () => app(UpdatePhoto::class)->handle($photo, $text['alt'], $text['caption']), "photoText.{$photo->id}.")) {
            $this->showSaved(__('website.photo_panel.saved'));
        }
    }

    /** Moves a photo one place up or down ($direction `up` or `down`) among the owner's photos. */
    public function movePhoto(string $photoId = '', string $direction = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $photo = $this->panelPhoto($photoId);

        $ids = OneStep::move(array_values(array_map(fn (WebsitePhoto $each): string => $each->id, $this->panelPhotos()->all())), $photo->id, $direction);
        if ($ids !== null) {
            $this->attempt(fn () => app(ReorderPhotos::class)->handle($ids), fields: ['photos' => 'photoError']);
        }
    }

    public function setCover(string $photoId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $photo = $this->panelPhoto($photoId);

        if ($this->attempt(fn () => app(SetCoverPhoto::class)->handle($photo), fields: ['photo' => 'photoError'])) {
            $this->showSaved(__('website.photo_panel.cover_set'));
        }
    }

    /** Queues again the public copies of a photo that should be on the website and is not (RetryPublicPhoto). */
    public function retryPhoto(string $photoId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $photo = $this->panelPhoto($photoId);

        if ($this->attempt(fn () => app(RetryPublicPhoto::class)->handle($photo), fields: ['photo' => 'photoError'])) {
            $this->showSaved(__('website.photo_panel.retried'));
        }
    }

    /** Asks to confirm the delete of one of the owner's photos (deletePhoto() does it). */
    public function askDeletePhoto(string $photoId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $this->deletingPhotoId = $this->panelPhoto($photoId)->id;
    }

    public function cancelDeletePhoto(): void
    {
        $this->deletingPhotoId = null;
    }

    /** Deletes the photo asked about (askDeletePhoto): its public copies and its row; the stored original stays. */
    public function deletePhoto(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $photo = $this->panelPhoto($this->deletingPhotoId ?? '');
        $this->deletingPhotoId = null;

        if ($this->attempt(fn () => app(DeletePhoto::class)->handle($photo), fields: ['photo' => 'photoError'])) {
            unset($this->photoText[$photo->id]);
            $this->showSaved(__('website.photo_panel.deleted'));
        }
    }

    /** Fills each photo's description and caption from the stored ones (on mount). */
    private function loadPhotoText(): void
    {
        foreach ($this->panelPhotos() as $photo) {
            $this->photoText[$photo->id] = ['alt' => $photo->alt, 'caption' => $photo->caption ?? ''];
        }
    }

    /**
     * The owner's photos by position (the order Up and Down change), each with its thumbnail's address: its smallest
     * public copy once written, else a short-lived private link to the original (the stored files read in one query):
     * what the photo panel view lists.
     *
     * @return list<array{photo: WebsitePhoto, url: string}>
     */
    private function panelPhotoRows(): array
    {
        $urls = app(PhotoUrls::class);
        $thumbnail = min(PublicImages::WIDTHS);

        return array_values($this->panelPhotos()->load('file')->map(fn (WebsitePhoto $photo): array => [
            'photo' => $photo,
            'url' => $urls->public($photo, $thumbnail) ?? $urls->preview($photo),
        ])->all());
    }

    /** One of the owner's photos (a photo of another album or event, or of none, is not found). */
    private function panelPhoto(string $photoId): WebsitePhoto
    {
        return $this->ownedPhotos()->whereKey($photoId)->firstOrFail();
    }

    /** @return Collection<int, WebsitePhoto> the owner's photos by position */
    private function panelPhotos(): Collection
    {
        return $this->ownedPhotos()->orderBy('position')->orderBy('id')->get();
    }

    /** @return Builder<WebsitePhoto> */
    private function ownedPhotos(): Builder
    {
        $owner = $this->photoOwner();

        return WebsitePhoto::query()->where($owner instanceof WebsiteAlbum ? 'album_id' : 'event_id', $owner->id);
    }
}
