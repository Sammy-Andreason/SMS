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
use Illuminate\Database\QueryException;

/**
 * Deletes a photo of an album or an event (offered only in their photo panels; a page box's photo is tidied by W9's
 * publish and discard): withdraws it (its public copies, every width, are deleted by a queued, retried job after commit) and deletes its
 * `website_photos` row, audited as `website.photo.deleted` (the website's delete exception, ARCHITECTURE 3.4; plan N6).
 * Its stored original (the `files` row and its object) is never deleted. Refused while anything still points at the
 * photo (a post's cover, a person's portrait: their foreign keys RESTRICT the delete), as
 * `photo|website.photos.in_use`; nothing changes then. Needs website.manage.
 */
final readonly class DeletePhoto
{
    /** Postgres' foreign_key_violation. */
    private const string FOREIGN_KEY_VIOLATION = '23503';

    public function __construct(private CurrentSchool $current, private PublicPhotos $publicPhotos) {}

    public function handle(WebsitePhoto $photo): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        try {
            // One transaction: a refused delete rolls the withdraw back too, and its after-commit delete is dropped.
            Transactions::run(function () use ($photo): void {
                $this->publicPhotos->withdraw($photo);
                $photo->delete();
            });
        } catch (QueryException $e) {
            if ($e->getCode() === self::FOREIGN_KEY_VIOLATION) {
                $photo->refresh(); // as it is again, published or not

                throw new FieldError('photo', 'website.photos.in_use');
            }

            throw $e;
        }
    }
}
