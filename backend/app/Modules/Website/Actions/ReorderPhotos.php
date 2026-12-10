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
 * Puts one album's or one event's photos in the order given (positions 1, 2, ...). $photoIds must be exactly that
 * item's photos, each once; anything else (a photo of another item or none, one left out, one twice, one gone) is
 * refused as `photos|website.photos.reorder_mismatch`, so the editor reloads. Needs website.manage.
 */
final readonly class ReorderPhotos
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  list<string>  $photoIds
     */
    public function handle(array $photoIds): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);
        $mismatch = new FieldError('photos', 'website.photos.reorder_mismatch');

        if ($photoIds === [] || count(array_unique($photoIds)) !== count($photoIds)) {
            throw $mismatch;
        }

        Transactions::run(function () use ($photoIds, $mismatch): void {
            $photos = WebsitePhoto::query()->whereIn('id', $photoIds)->lockForUpdate()->get()->keyBy('id');
            $first = $photos->first();
            if ($first === null || $photos->count() !== count($photoIds)) {
                throw $mismatch;
            }

            $column = $first->album_id !== null ? 'album_id' : ($first->event_id !== null ? 'event_id' : throw $mismatch);
            $all = WebsitePhoto::query()->where($column, $first->getAttribute($column))->pluck('id')->sort()->values()->all();
            $given = $photoIds;
            sort($given);
            if ($all !== $given) {
                throw $mismatch;
            }

            foreach ($photoIds as $index => $id) {
                $photo = $photos->get($id) ?? throw $mismatch;
                $photo->position = $index + 1;
                $photo->save();
            }
        });
    }
}
