<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffPosition;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the staff member in the current school unless given one.
 *
 * @extends Factory<StaffPosition>
 */
class StaffPositionFactory extends Factory
{
    protected $model = StaffPosition::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'title' => 'Facilitator',
            'department' => null,
            'effective_from' => fake()->unique()->date(),
        ];
    }
}
