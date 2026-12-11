<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Photos\PublicPhotos;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Queues the public copies of a photo that should be on the website and is not (`public` with no `public_at`: its
 * write job failed its last try, or never ran), again (PublicPhotos::publish). Decided on the photo's row as locked
 * now. A photo that is not shown on the website (a draft event's) is refused (`photo|website.photos.not_public`); one
 * whose copies are written already is left as it is. Needs website.manage.
 */
final readonly class RetryPublicPhoto
{
    public function __construct(private CurrentSchool $current, private PublicPhotos $publicPhotos) {}

    public function handle(WebsitePhoto $photo): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        Transactions::run(function () use ($photo): void {
            $locked = WebsitePhoto::query()->lockForUpdate()->findOrFail($photo->id);
            if (! $locked->public) {
                throw new FieldError('photo', 'website.photos.not_public');
            }

            $this->publicPhotos->publish($locked);
        });
    }
}
