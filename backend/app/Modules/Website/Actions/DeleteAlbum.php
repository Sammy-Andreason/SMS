<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Deletes a gallery album (the screen asks to confirm first; the website's delete exception, ARCHITECTURE 3.4, plan
 * N6), audited as `website.album.deleted`, with every one of its photos (DeletePhoto: withdrawn, every public width
 * deleted after commit, the row deleted, the stored original kept). One transaction: a refused photo keeps the album
 * too, refused in the album's words (`album|website.album.photo_in_use`). The other albums keep their order. Needs
 * website.manage.
 */
final readonly class DeleteAlbum
{
    public function __construct(private CurrentSchool $current, private DeletePhoto $deletePhoto) {}

    public function handle(WebsiteAlbum $album): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        try {
            Transactions::run(function () use ($album): void {
                // The album's row locked first, as UploadPhotos locks it: a photo being added waits, or is added
                // before these are read, never between (its foreign key would then refuse the delete).
                WebsiteAlbum::query()->lockForUpdate()->findOrFail($album->id);
                // The photos first: their foreign key to the album would refuse its delete.
                foreach ($album->photos()->get() as $photo) {
                    $this->deletePhoto->handle($photo);
                }
                $album->delete();
            });
        } catch (FieldError $e) {
            // DeletePhoto speaks of one photo; the editor asked to delete the album.
            throw $e->messageKey === 'website.photos.in_use' ? new FieldError('album', 'website.album.photo_in_use') : $e;
        }
    }
}
