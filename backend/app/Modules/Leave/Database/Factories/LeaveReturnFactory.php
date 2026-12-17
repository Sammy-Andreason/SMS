<?php

declare(strict_types=1);

namespace App\Modules\Leave\Database\Factories;

use App\Modules\Leave\Models\LeaveReturn;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\People\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A new staff member back from leave year 2027 of a new leave type, archived a year and more before now. A factory
 * return lapses nothing (LapseLeaveOnReturn does).
 *
 * @extends Factory<LeaveReturn>
 */
class LeaveReturnFactory extends Factory
{
    protected $model = LeaveReturn::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'leave_type_id' => LeaveType::factory(),
            'leave_year' => 2027,
            'archived_at' => now()->subYears(2),
        ];
    }
}
