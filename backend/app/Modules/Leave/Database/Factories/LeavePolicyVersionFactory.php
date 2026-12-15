<?php

declare(strict_types=1);

namespace App\Modules\Leave\Database\Factories;

use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Ten days a year from 2027, no carry-forward, for a new leave type unless one is given.
 *
 * @extends Factory<LeavePolicyVersion>
 */
class LeavePolicyVersionFactory extends Factory
{
    protected $model = LeavePolicyVersion::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'leave_type_id' => LeaveType::factory(),
            'effective_year' => 2027,
            'yearly_days' => 10,
            'carries_forward' => false,
            'carry_forward_cap' => null,
        ];
    }
}
