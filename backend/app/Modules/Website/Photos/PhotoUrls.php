<?php

declare(strict_types=1);

namespace App\Modules\Website\Photos;

use App\Modules\Website\Models\WebsitePhoto;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Files\PublicImages;

/**
 * The addresses of a website photo: its public copy (only once written), or, for the staff preview, a short-lived
 * signed link to its private original, shown inline. Both go inside CSS url('...') (the public photo component), so
 * neither may hold a quote, a parenthesis, a backslash or a space: the public address is checked for them by
 * PublicImages::url; the preview's is the signed files route of the school's slug and the file's UUID, which cannot hold them
 * (PublicPhotosTest pins both against a strict pattern).
 */
final readonly class PhotoUrls
{
    /** How long a preview's link to a private original lasts: long enough to look through a previewed page. */
    public const int PREVIEW_MINUTES = 60;

    public function __construct(private PublicImages $images, private FileStore $files) {}

    /** The public copy of $photo at $width (one of PublicImages::WIDTHS), or null until its copies are written. */
    public function public(WebsitePhoto $photo, int $width): ?string
    {
        if (! $photo->public || $photo->public_at === null) {
            return null;
        }

        return $this->images->url($photo->school_id, $photo->id, $width, $photo->extension);
    }

    /** A signed link to the private original, shown inline: for the staff preview only (it checks website.manage). */
    public function preview(WebsitePhoto $photo): string
    {
        // The stored file loaded with the photo (the photo panel loads them for every photo at once), else read here.
        $file = $photo->relationLoaded('file') ? $photo->file : null;
        $file ??= StoredFile::query()->findOrFail($photo->file_id);

        return $this->files->temporaryUrl($file, self::PREVIEW_MINUTES, inline: true);
    }
}
