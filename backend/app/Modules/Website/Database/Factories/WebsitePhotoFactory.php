<?php

declare(strict_types=1);

namespace App\Modules\Website\Database\Factories;

use App\Modules\Website\Models\WebsitePhoto;
use App\Platform\Files\Models\StoredFile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tests only: a photo row owned by nothing, over a stored file (the files factory's). A photo with real pixels, and
 * public copies, is made through UploadPhoto or UploadPhotos.
 *
 * @extends Factory<WebsitePhoto>
 */
class WebsitePhotoFactory extends Factory
{
    protected $model = WebsitePhoto::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'file_id' => StoredFile::factory(),
            'album_id' => null,
            'event_id' => null,
            'alt' => 'A photo',
            'caption' => null,
            'position' => 0,
            'is_cover' => false,
            'extension' => 'jpg',
        ];
    }
}
