<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Changes a website photo's alt text (required: `alt|website.photos.alt_required`; at most 255 characters:
 * `alt|website.photos.alt_too_long`) and caption (blank: none; at most MAX_CAPTION characters). Its copies keep their
 * address: only the words change. Needs website.manage.
 */
final readonly class UpdatePhoto
{
    public const int MAX_CAPTION = 500;

    public function __construct(private CurrentSchool $current) {}

    public function handle(WebsitePhoto $photo, string $alt, ?string $caption): WebsitePhoto
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        $photo->fill([
            'alt' => FieldInput::text($alt, new FieldError('alt', 'website.photos.alt_too_long')) ?? throw new FieldError('alt', 'website.photos.alt_required'),
            'caption' => FieldInput::text($caption, new FieldError('caption', 'website.photos.caption_invalid'), self::MAX_CAPTION),
        ])->save();

        return $photo;
    }
}
