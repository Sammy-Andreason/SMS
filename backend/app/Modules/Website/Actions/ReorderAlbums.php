<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Positions;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Puts the school's gallery albums in the order given (positions 1, 2, ...). $albumIds must be exactly the school's
 * albums, each once; anything else (one left out, one twice, one gone or another school's) is refused as
 * `albums|website.album.reorder_mismatch`, so the screen reloads. Needs website.manage.
 */
final readonly class ReorderAlbums
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  list<string>  $albumIds
     */
    public function handle(array $albumIds): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);
        $mismatch = new FieldError('albums', 'website.album.reorder_mismatch');

        Positions::refuseMalformed($albumIds, $mismatch);

        Transactions::run(function () use ($albumIds, $mismatch): void {
            Positions::apply(WebsiteAlbum::query()->lockForUpdate()->get()->keyBy('id'), $albumIds, $mismatch);
        });
    }
}
