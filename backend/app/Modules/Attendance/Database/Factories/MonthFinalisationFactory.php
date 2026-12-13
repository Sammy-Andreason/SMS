<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Attendance\Models\MonthFinalisation;
use App\Platform\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * April 2026, finalised now by a new user unless given one.
 *
 * @extends Factory<MonthFinalisation>
 */
class MonthFinalisationFactory extends Factory
{
    protected $model = MonthFinalisation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['month' => '2026-04-01', 'finalised_by_user_id' => User::factory(), 'finalised_at' => now()];
    }
}
