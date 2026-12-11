<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Photos\PublicPhotos;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Files\FileStore;
use App\Platform\Files\PublicImages;
use App\Platform\Files\UploadRefused;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Http\UploadedFile;
use LogicException;

/**
 * Adds photos to an album or an event, several at once (the photo panels; website plan W4, W7, W8): at most MAX in one
 * go (plan N29: PHP's max_file_uploads; `photos|website.photos.too_many`), each a JPEG, PNG or WebP stored privately
 * and re-encoded (FileStore::putImage; anything else is refused in words on `photos`). One refused file refuses the
 * whole batch: no photo is added. Alt text is $defaultAlt, or the album's name or the event's title when blank. They
 * go after the item's photos already there. A photo added to an album (albums have no draft), or to an event already
 * published, is published at once (its public copies are written after commit); one added to a draft event waits for
 * the event's publish (W7). Needs website.manage.
 */
final readonly class UploadPhotos
{
    /** The most photos in one upload (plan N29). */
    public const int MAX = 20;

    public function __construct(private CurrentSchool $current, private FileStore $files, private PublicPhotos $publicPhotos) {}

    /**
     * @param  list<UploadedFile>  $files
     * @return list<WebsitePhoto>
     */
    public function handle(array $files, ?WebsiteAlbum $album, ?WebsiteEvent $event, string $defaultAlt): array
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        if (($album === null) === ($event === null)) {
            throw new LogicException('Photos added in a batch belong to an album or an event: one of them, never both.');
        }
        if ($files === []) {
            throw new FieldError('photos', 'website.photos.required');
        }
        if (count($files) > self::MAX) {
            throw new FieldError('photos', 'website.photos.too_many');
        }

        $missing = new FieldError('alt', 'website.photos.alt_required');
        $alt = FieldInput::text($defaultAlt, new FieldError('alt', 'website.photos.alt_too_long'))
            ?? FieldInput::text($album->name ?? $event->title ?? null, $missing, PHP_INT_MAX) ?? throw $missing;

        return Transactions::run(function () use ($files, $album, $event, $alt): array {
            // The owner's row locked, so a delete of it waits for these photos (or they wait for it, and its row is
            // gone). The event's status as stored, under that lock, not the caller's copy: an unpublish that committed
            // since keeps these photos private, and one still running waits and then withdraws them with the rest.
            if ($album !== null) {
                WebsiteAlbum::query()->lockForUpdate()->findOrFail($album->id);
            }
            $publish = $event === null || WebsiteEvent::query()->lockForUpdate()->findOrFail($event->id)->isPublished();
            $owner = WebsitePhoto::query();
            $owner = $album !== null ? $owner->where('album_id', $album->id) : $owner->where('event_id', $event?->id);
            $last = $owner->max('position');
            $position = is_numeric($last) ? (int) $last : 0;

            $photos = [];
            foreach ($files as $file) {
                try {
                    $stored = $this->files->putImage($file, 'website');
                } catch (UploadRefused $e) {
                    // The batch's field is `photos`, not the store's `file`.
                    throw match ($e->messageKey) {
                        'files.not_an_image' => new FieldError('photos', 'files.not_an_image'),
                        'files.too_large' => new FieldError('photos', 'files.too_large'),
                        'files.image_too_large' => new FieldError('photos', 'files.image_too_large'),
                        'files.unreadable' => new FieldError('photos', 'files.unreadable'),
                        default => $e,
                    };
                }

                $photo = WebsitePhoto::query()->create([
                    'file_id' => $stored->id,
                    'album_id' => $album?->id,
                    'event_id' => $event?->id,
                    'alt' => $alt,
                    'position' => ++$position,
                    'extension' => PublicImages::EXTENSIONS[$stored->mime],
                ]);
                if ($publish) {
                    $this->publicPhotos->publish($photo);
                }
                $photos[] = $photo;
            }

            return $photos;
        });
    }
}
