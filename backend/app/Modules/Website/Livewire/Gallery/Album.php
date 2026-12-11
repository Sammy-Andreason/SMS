<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire\Gallery;

use App\Modules\Website\Actions\DeletePhoto;
use App\Modules\Website\Actions\ReorderPhotos;
use App\Modules\Website\Actions\SaveAlbum;
use App\Modules\Website\Actions\SetCoverPhoto;
use App\Modules\Website\Actions\UpdatePhoto;
use App\Modules\Website\Actions\UploadPhotos;
use App\Modules\Website\Models\WebsiteAlbum;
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
 * `/website/gallery/{album}`: one gallery album (website plan W8): its name (renamed through SaveAlbum) and its photo
 * panel (several photos uploaded at once and on the site at once, albums having no draft; moved up or down, a cover
 * picked for the home page's mosaic, each described and captioned, deleted with a confirm). It links to the gallery on
 * the site. Every write re-checks website.manage first, and touches only this album's photos. The photo panel is the
 * event form's (Events\Form), for an album.
 */
#[Layout('ui::layouts.school')]
class Album extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    /** Every method the screen writes through (ScreenPermissionsTest's form walk calls each with no arguments). */
    public const array SUBMITS = ['save', 'uploadPhotos', 'savePhoto', 'movePhoto', 'setCover', 'deletePhoto'];

    #[Locked]
    public string $recordId = '';

    public string $name = '';

    /** @var array<int, mixed> the photos being chosen for upload */
    public array $photos = [];

    /** What the uploaded photos show (blank: the album's name). */
    public string $photoAlt = '';

    /** @var array<string, array{alt: string, caption: string}> each photo's description and caption, by its id */
    public array $photoText = [];

    /** Where a refusal about one photo (`photo|...`, `photos|...` from a reorder) shows, above the photo list. */
    public string $photoError = '';

    /** The photo whose delete is being confirmed. */
    #[Locked]
    public ?string $deletingPhotoId = null;

    public function mount(WebsiteAlbum $album): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);

        $this->recordId = $album->id;
        $this->name = $album->name;
        foreach ($this->photosOf($album) as $photo) {
            $this->photoText[$photo->id] = ['alt' => $photo->alt, 'caption' => $photo->caption ?? ''];
        }
    }

    /** Renames the album. */
    public function save(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $album = $this->album();

        $saved = $this->handleFieldErrors(fn (): WebsiteAlbum => app(SaveAlbum::class)->handle($album, $this->name));
        if ($saved !== null) {
            $this->showSaved(__('website.gallery.saved', ['name' => $saved->name]));
        }
    }

    public function uploadPhotos(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $album = $this->album();
        $files = array_values(array_filter($this->photos, fn (mixed $file): bool => $file instanceof UploadedFile));

        $added = $this->handleFieldErrors(
            fn (): array => app(UploadPhotos::class)->handle($files, $album, null, $this->photoAlt),
            fields: ['alt' => 'photoAlt'],
        );

        if ($added !== null) {
            foreach ($added as $photo) {
                $this->photoText[$photo->id] = ['alt' => $photo->alt, 'caption' => ''];
            }
            $this->photos = [];
            $this->photoAlt = '';
            $this->showSaved(trans_choice('website.gallery.photos_added', count($added), ['count' => count($added)]));
        }
    }

    public function savePhoto(string $photoId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $photo = $this->photo($photoId);
        $text = $this->photoText[$photo->id] ?? ['alt' => '', 'caption' => ''];

        if ($this->attempt(fn () => app(UpdatePhoto::class)->handle($photo, $text['alt'], $text['caption']), "photoText.{$photo->id}.")) {
            $this->showSaved(__('website.gallery.photo_saved'));
        }
    }

    /** Moves a photo one place up or down ($direction `up` or `down`) among this album's photos. */
    public function movePhoto(string $photoId = '', string $direction = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $photo = $this->photo($photoId);

        $ids = array_values(array_map(fn (WebsitePhoto $each): string => $each->id, $this->photosOf($this->album())->all()));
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
            $this->showSaved(__('website.gallery.cover_set'));
        }
    }

    /** Asks to confirm the delete of one of this album's photos (deletePhoto() does it). */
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
            $this->showSaved(__('website.gallery.photo_deleted'));
        }
    }

    private function album(): WebsiteAlbum
    {
        return WebsiteAlbum::query()->whereKey($this->recordId)->firstOrFail();
    }

    /** One of this album's photos (a photo of another album, of an event or of none, is not found). */
    private function photo(string $photoId): WebsitePhoto
    {
        return WebsitePhoto::query()->where('album_id', $this->album()->id)->whereKey($photoId)->firstOrFail();
    }

    /** @return Collection<int, WebsitePhoto> the album's photos by position (the order Up and Down change, and the site's) */
    private function photosOf(WebsiteAlbum $album): Collection
    {
        return $album->photos()->orderBy('position')->orderBy('id')->get();
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $album = $this->album();
        $title = __('website.gallery.edit', ['name' => $album->name]);
        $urls = app(PhotoUrls::class);

        return view('website::livewire.gallery.album', [
            'title' => $title,
            // Each with a short-lived private link for its thumbnail.
            'albumPhotos' => $this->photosOf($album)->map(fn (WebsitePhoto $photo): array => [
                'photo' => $photo,
                'url' => $urls->preview($photo),
            ])->all(),
            // The gallery on the site (its public address): albums have no draft.
            'siteUrl' => (new SiteUrls(SiteContext::forPreview(app(CurrentSchool::class))))->to('gallery'),
            'backUrl' => route('website.gallery', ['school' => $school]),
        ])->title($title);
    }
}
