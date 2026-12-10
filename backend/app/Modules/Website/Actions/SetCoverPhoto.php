<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Makes $photo its album's or event's cover, in place of the one before (one cover each, a partial unique index).
 * A photo of neither is refused (`photo|website.photos.not_in_item`). Needs website.manage.
 */
final readonly class SetCoverPhoto
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(WebsitePhoto $photo): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        $column = $photo->album_id !== null ? 'album_id' : ($photo->event_id !== null ? 'event_id' : null);
        if ($column === null) {
            throw new FieldError('photo', 'website.photos.not_in_item');
        }

        Transactions::run(function () use ($photo, $column): void {
            $covers = WebsitePhoto::query()->where($column, $photo->getAttribute($column))->where('is_cover', true)->whereKeyNot($photo->id)->get();
            foreach ($covers as $cover) {
                $cover->is_cover = false;
                $cover->save();
            }

            $photo->is_cover = true;
            $photo->save();
        });
    }
}
