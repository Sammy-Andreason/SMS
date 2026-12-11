<?php

declare(strict_types=1);

namespace App\Modules\Website\Database\Factories;

use App\Modules\Website\Models\WebsitePeopleGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WebsitePeopleGroup>
 */
class WebsitePeopleGroupFactory extends Factory
{
    protected $model = WebsitePeopleGroup::class;

    private static int $next = 1;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $n = self::$next++;

        return ['name' => 'Group '.$n, 'position' => $n];
    }
}
