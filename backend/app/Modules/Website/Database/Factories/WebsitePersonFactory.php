<?php

declare(strict_types=1);

namespace App\Modules\Website\Database\Factories;

use App\Modules\Website\Models\WebsitePeopleGroup;
use App\Modules\Website\Models\WebsitePerson;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A named person with no photo, in a group of their own unless one is given.
 *
 * @extends Factory<WebsitePerson>
 */
class WebsitePersonFactory extends Factory
{
    protected $model = WebsitePerson::class;

    private static int $next = 1;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $n = self::$next++;

        return [
            'group_id' => WebsitePeopleGroup::factory(),
            'name' => 'Person '.$n,
            'role' => 'Board Member',
            'photo_id' => null,
            'position' => $n,
        ];
    }
}
