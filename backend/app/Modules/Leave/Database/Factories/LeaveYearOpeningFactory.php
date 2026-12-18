<?php

declare(strict_types=1);

namespace App\Modules\Leave\Database\Factories;

use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\People\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Leave year 2027 opened for a new staff member and a new leave type, on that type's own 2027 policy version, with ten
 * days granted and none carried. A factory opening writes no ledger line (OpenLeaveYear does).
 *
 * @extends Factory<LeaveYearOpening>
 */
class LeaveYearOpeningFactory extends Factory
{
    protected $model = LeaveYearOpening::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'leave_type_id' => LeaveType::factory(),
            'leave_year' => 2027,
            'policy_version_id' => fn (array $attributes): string => LeavePolicyVersion::factory()->create(['leave_type_id' => $attributes['leave_type_id']])->id,
            'granted_days' => 10,
            'carried_days' => 0,
            'opened_at' => now(),
        ];
    }
}
