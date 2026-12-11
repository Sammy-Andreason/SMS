<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;

/**
 * Makes $photo its album's or event's cover, in place of the one before (one cover each, a partial unique index).
 * A photo of neither is refused (`photo|website.photos.not_in_item`). Another cover chosen for the same item in the
 * same instant makes the index refuse this one: answered in words (`photo|website.photos.cover_changed`), nothing
 * changed. Needs website.manage.
 */
final readonly class SetCoverPhoto
{
    /** The partial unique indexes that keep one cover per album and per event. */
    private const array ONE_COVER = ['website_photos_one_album_cover', 'website_photos_one_event_cover'];

    public function __construct(private CurrentSchool $current) {}

    public function handle(WebsitePhoto $photo): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        $column = $photo->album_id !== null ? 'album_id' : ($photo->event_id !== null ? 'event_id' : null);
        if ($column === null) {
            throw new FieldError('photo', 'website.photos.not_in_item');
        }

        try {
            Transactions::run(function () use ($photo, $column): void {
                $covers = WebsitePhoto::query()->where($column, $photo->getAttribute($column))->where('is_cover', true)->whereKeyNot($photo->id)->get();
                foreach ($covers as $cover) {
                    $cover->is_cover = false;
                    $cover->save();
                }

                $photo->is_cover = true;
                $photo->save();
            });
        } catch (QueryException $e) {
            if (! Violation::is($e, ...self::ONE_COVER)) {
                throw $e;
            }
            $photo->refresh();

            throw new FieldError('photo', 'website.photos.cover_changed');
        }
    }
}
