<?php

declare(strict_types=1);

namespace App\Modules\Leave\Database\Factories;

use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\People\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Two days of a new leave type in March 2027, waiting, for a new staff member unless one is given.
 *
 * @extends Factory<LeaveRequest>
 */
class LeaveRequestFactory extends Factory
{
    protected $model = LeaveRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'leave_type_id' => LeaveType::factory(),
            'from_date' => '2027-03-01',
            'to_date' => '2027-03-02',
            'half_day' => false,
            'days' => 2,
            'leave_year' => 2027,
            'reason' => 'A family wedding',
            'status' => LeaveRequestStatus::Waiting,
            'cancelled_at' => null,
        ];
    }
}
