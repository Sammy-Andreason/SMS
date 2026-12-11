<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire\Gallery;

use App\Modules\Website\Actions\DeleteAlbum;
use App\Modules\Website\Actions\ReorderAlbums;
use App\Modules\Website\Actions\SaveAlbum;
use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use App\Modules\Website\WebsitePermission;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/website/gallery`: the gallery's albums (website plan W8) in the order the site shows them, each with its number of
 * photos; an album added by its name (it then opens its own screen, to add photos), moved up or down, or deleted
 * with its photos once confirmed. Albums have no draft: an album with a photo is on the site. Every write re-checks
 * website.manage first (the route checks it too, plan N22) and goes through an Action.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** Every method the screen writes through (ScreenPermissionsTest's form walk calls each with no arguments). */
    public const array SUBMITS = ['save', 'moveAlbum', 'deleteAlbum'];

    /** The new album's name. */
    public string $name = '';

    /** Where a refusal of a move or a delete shows, above the list. */
    public string $albumError = '';

    /** The album whose delete is being confirmed. */
    #[Locked]
    public ?string $deletingAlbumId = null;

    public function mount(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
    }

    /** Adds an album by its name, last in the order, and opens its screen. */
    public function save(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);

        $album = $this->handleFieldErrors(fn (): WebsiteAlbum => app(SaveAlbum::class)->handle(null, $this->name));
        if ($album !== null) {
            $this->finishSave(__('website.gallery.added', ['name' => $album->name]), 'website.gallery.album', ['album' => $album->id]);
        }
    }

    /** Moves an album one place up or down ($direction `up` or `down`) in the gallery's order. */
    public function moveAlbum(string $albumId = '', string $direction = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $album = $this->album($albumId);

        $ids = array_values(array_map(fn (WebsiteAlbum $each): string => $each->id, $this->albums()->all()));
        $at = array_search($album->id, $ids, true);
        $to = match ($direction) {
            'up' => is_int($at) ? $at - 1 : -1,
            'down' => is_int($at) ? $at + 1 : -1,
            default => -1,
        };
        if (! is_int($at) || ! isset($ids[$to])) {
            return;
        }
        [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];

        $this->attempt(fn () => app(ReorderAlbums::class)->handle(array_values($ids)), fields: ['albums' => 'albumError']);
    }

    /** Asks to confirm the delete of an album (deleteAlbum() does it). */
    public function askDeleteAlbum(string $albumId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $this->deletingAlbumId = $this->album($albumId)->id;
    }

    public function cancelDeleteAlbum(): void
    {
        $this->deletingAlbumId = null;
    }

    /** Deletes the album asked about (askDeleteAlbum) with its photos: their public copies and rows; originals stay. */
    public function deleteAlbum(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $album = $this->album($this->deletingAlbumId ?? '');
        $this->deletingAlbumId = null;

        if ($this->attempt(fn () => app(DeleteAlbum::class)->handle($album), fields: ['photo' => 'albumError'])) {
            $this->showSaved(__('website.gallery.deleted', ['name' => $album->name]));
        }
    }

    private function album(string $albumId): WebsiteAlbum
    {
        return WebsiteAlbum::query()->whereKey($albumId)->firstOrFail();
    }

    /** @return Collection<int, WebsiteAlbum> the albums in the gallery's order, each with its number of photos */
    private function albums(): Collection
    {
        return WebsiteAlbum::query()->withCount('photos')->orderBy('position')->orderBy('id')->get();
    }

    public function render(): View
    {
        $deleting = $this->deletingAlbumId === null ? null : WebsiteAlbum::query()->whereKey($this->deletingAlbumId)->first();

        return view('website::livewire.gallery.index', [
            'albums' => $this->albums(),
            'deleting' => $deleting,
            'siteUrl' => (new SiteUrls(SiteContext::forPreview(app(CurrentSchool::class))))->to('gallery'),
            'school' => app(CurrentSchool::class)->require(),
        ])->title(__('website.gallery.title'));
    }
}
