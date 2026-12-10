<?php

declare(strict_types=1);

namespace App\Modules\Website\Database\Factories;

use App\Modules\Website\Models\WebsiteAlbum;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WebsiteAlbum>
 */
class WebsiteAlbumFactory extends Factory
{
    protected $model = WebsiteAlbum::class;

    private static int $next = 1;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $n = self::$next++;

        return ['name' => 'Album '.$n, 'position' => $n];
    }
}
