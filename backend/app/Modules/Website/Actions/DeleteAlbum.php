<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Deletes a gallery album (the screen asks to confirm first; the website's delete exception, ARCHITECTURE 3.4, plan
 * N6), audited as `website.album.deleted`, with every one of its photos (DeletePhoto: withdrawn, every public width
 * deleted after commit, the row deleted, the stored original kept). One transaction: a refused photo keeps the album
 * too. The other albums keep their order. Needs website.manage.
 */
final readonly class DeleteAlbum
{
    public function __construct(private CurrentSchool $current, private DeletePhoto $deletePhoto) {}

    public function handle(WebsiteAlbum $album): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        Transactions::run(function () use ($album): void {
            // The photos first: their foreign key to the album would refuse its delete.
            foreach ($album->photos()->get() as $photo) {
                $this->deletePhoto->handle($photo);
            }
            $album->delete();
        });
    }
}
