<?php

declare(strict_types=1);

namespace App\Modules\Website\Models;

use App\Modules\Website\Database\Factories\WebsiteAlbumFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A gallery album of the school's website (W8 adds its screens). Albums have no draft: a photo added to one is
 * published at once (UploadPhotos).
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property int $position
 */
#[Fillable(['name', 'position'])]
#[Classified(DataClass::Config)]
#[UseFactory(WebsiteAlbumFactory::class)]
class WebsiteAlbum extends Model
{
    /** @use HasFactory<WebsiteAlbumFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'website_albums';

    /** @return HasMany<WebsitePhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(WebsitePhoto::class, 'album_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
