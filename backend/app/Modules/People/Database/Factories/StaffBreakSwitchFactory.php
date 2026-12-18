<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffBreakSwitch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the staff member in the current school unless given one (with no history of their own: this row is it).
 *
 * @extends Factory<StaffBreakSwitch>
 */
class StaffBreakSwitchFactory extends Factory
{
    protected $model = StaffBreakSwitch::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['staff_id' => Staff::factory()->withoutBreakSwitch(), 'works_during_breaks' => true, 'effective_from' => '2000-01-03'];
    }
}
