<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire\Gallery;

use App\Modules\Website\Actions\SaveAlbum;
use App\Modules\Website\Livewire\PhotoPanel;
use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use App\Modules\Website\WebsitePermission;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * `/website/gallery/{album}`: one gallery album (website plan W8): its name (renamed through SaveAlbum) and its photo
 * panel (PhotoPanel: several photos uploaded at once and on the site at once, albums having no draft; moved up or
 * down, a cover picked for the home page's mosaic, each described and captioned, deleted with a confirm). It links to
 * the gallery on the site. Every write re-checks website.manage first, and touches only this album's photos.
 */
#[Layout('ui::layouts.school')]
class Album extends Component
{
    use HandlesFieldErrors, PhotoPanel, RequiresPermission, WithFileUploads;

    /** Every method the screen writes through (ScreenPermissionsTest's form walk calls each with no arguments). */
    public const array SUBMITS = ['save', 'uploadPhotos', 'savePhoto', 'movePhoto', 'setCover', 'retryPhoto', 'deletePhoto'];

    #[Locked]
    public string $recordId = '';

    public string $name = '';

    public function mount(WebsiteAlbum $album): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);

        $this->recordId = $album->id;
        $this->name = $album->name;
        $this->loadPhotoText();
    }

    /** Renames the album. */
    public function save(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $album = $this->photoOwner();

        $saved = $this->handleFieldErrors(fn (): WebsiteAlbum => app(SaveAlbum::class)->handle($album, $this->name));
        if ($saved !== null) {
            $this->showSaved(__('website.gallery.saved', ['name' => $saved->name]));
        }
    }

    private function photoOwner(): WebsiteAlbum
    {
        return WebsiteAlbum::query()->whereKey($this->recordId)->firstOrFail();
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $title = __('website.gallery.edit', ['name' => $this->photoOwner()->name]);

        return view('website::livewire.gallery.album', [
            'title' => $title,
            'panelPhotos' => $this->panelPhotoRows(),
            // The gallery on the site (its public address): albums have no draft.
            'siteUrl' => (new SiteUrls(SiteContext::forPreview(app(CurrentSchool::class))))->to('gallery'),
            'backUrl' => route('website.gallery', ['school' => $school]),
        ])->title($title);
    }
}
