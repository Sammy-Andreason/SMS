<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;

/**
 * Writes a gallery album (website plan W8): a new one, last in the gallery's order, or $album renamed. The name is
 * trimmed, 1 to MAX_NAME characters, and unique in the school (`name|website.album.name_taken`; an album keeps its
 * own). Albums have no draft: the album is on the site as soon as it has a public photo. Needs website.manage.
 */
final readonly class SaveAlbum
{
    public const int MAX_NAME = 100;

    /** Postgres' unique_violation: another album took the name in the same instant. */
    private const string UNIQUE_VIOLATION = '23505';

    public function __construct(private CurrentSchool $current) {}

    public function handle(?WebsiteAlbum $album, string $name): WebsiteAlbum
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        $missing = new FieldError('name', 'website.album.name_required');
        $name = FieldInput::text($name, new FieldError('name', 'website.album.name_too_long'), self::MAX_NAME) ?? throw $missing;
        $taken = new FieldError('name', 'website.album.name_taken');

        if (WebsiteAlbum::query()->where('name', $name)->when($album?->exists, fn ($query) => $query->whereKeyNot($album?->id))->exists()) {
            throw $taken;
        }

        try {
            return Transactions::run(function () use ($album, $name): WebsiteAlbum {
                $album ??= new WebsiteAlbum;
                if (! $album->exists) {
                    $last = WebsiteAlbum::query()->max('position');
                    $album->position = (is_numeric($last) ? (int) $last : 0) + 1;
                }
                $album->name = $name;
                $album->save();

                return $album;
            });
        } catch (QueryException $e) {
            throw $e->getCode() === self::UNIQUE_VIOLATION ? $taken : $e;
        }
    }
}
