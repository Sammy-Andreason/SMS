<?php

declare(strict_types=1);

namespace App\Modules\Website\Models;

use App\Modules\Website\Database\Factories\WebsitePhotoFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A photo of the school's website (W4): its private original (`files`, never deleted), the album or event it belongs
 * to (neither for a page box's photo), alt text and caption, order and cover. `public` says it should have public
 * copies (the item showing it is published: Photos\PublicPhotos), `public_at` when WritePhotoRenditions wrote them;
 * its public address exists only once that is set (Photos\PhotoUrls).
 *
 * @property string $id
 * @property string $school_id
 * @property string $file_id
 * @property string|null $album_id
 * @property string|null $event_id
 * @property string $alt
 * @property string|null $caption
 * @property int $position
 * @property bool $is_cover
 * @property bool $public
 * @property CarbonImmutable|null $public_at
 * @property string $extension jpg, png or webp: the original's and its copies'
 */
#[Fillable(['file_id', 'album_id', 'event_id', 'alt', 'caption', 'position', 'is_cover', 'extension'])]
#[Classified(DataClass::Config)]
#[UseFactory(WebsitePhotoFactory::class)]
class WebsitePhoto extends Model
{
    /** @use HasFactory<WebsitePhotoFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'website_photos';

    /** The columns' defaults, so a new photo reads them before it is reloaded. */
    protected $attributes = ['is_cover' => false, 'public' => false, 'position' => 0];

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }

    /** @return BelongsTo<WebsiteAlbum, $this> */
    public function album(): BelongsTo
    {
        return $this->belongsTo(WebsiteAlbum::class, 'album_id');
    }

    /** @return BelongsTo<WebsiteEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(WebsiteEvent::class, 'event_id');
    }

    /**
     * The order an event's pages show its photos in (and an album's, to find its cover): the cover first, then by
     * position. It picks no photos: PublicSite adds its own filter to public ones, the staff preview shows them all.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function coverFirst(Builder $query): void
    {
        $query->orderByDesc('is_cover')->orderBy('position')->orderBy('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_cover' => 'boolean',
            'public' => 'boolean',
            'public_at' => 'immutable_datetime',
        ];
    }
}
