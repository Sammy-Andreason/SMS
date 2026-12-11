<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Files\FileStore;
use App\Platform\Files\PublicImages;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Http\UploadedFile;

/**
 * Stores one photo for a single photo box (a page box, a post's cover, a person's portrait; W6, W9, W10), owned by
 * no album or event and not published: the Action that publishes what shows it publishes the photo (PublicPhotos).
 * A JPEG, PNG or WebP only, re-encoded (FileStore::putImage; refused on `file`). $alt is required
 * (`alt|website.photos.alt_required`), at most 255 characters (`alt|website.photos.alt_too_long`); the screen passes
 * the item's title as its default. Needs website.manage.
 */
final readonly class UploadPhoto
{
    public function __construct(private CurrentSchool $current, private FileStore $files) {}

    public function handle(UploadedFile $file, string $alt): WebsitePhoto
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);
        $alt = FieldInput::text($alt, new FieldError('alt', 'website.photos.alt_too_long')) ?? throw new FieldError('alt', 'website.photos.alt_required');

        return Transactions::run(function () use ($file, $alt): WebsitePhoto {
            $stored = $this->files->putImage($file, 'website');

            return WebsitePhoto::query()->create([
                'file_id' => $stored->id,
                'alt' => $alt,
                'position' => 0,
                'extension' => PublicImages::EXTENSIONS[$stored->mime],
            ]);
        });
    }
}
