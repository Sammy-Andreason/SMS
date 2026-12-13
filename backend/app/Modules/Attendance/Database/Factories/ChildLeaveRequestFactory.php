<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Attendance\LeaveReason;
use App\Modules\Attendance\LeaveStatus;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A waiting request for Thursday 7 May 2026, one school day, of a new student, section and guardian unless given.
 *
 * @extends Factory<ChildLeaveRequest>
 */
class ChildLeaveRequestFactory extends Factory
{
    protected $model = ChildLeaveRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => Student::factory(),
            'section_id' => Section::factory(),
            'asked_by_guardian_id' => Guardian::factory(),
            'first_day' => '2026-05-07',
            'last_day' => '2026-05-07',
            'school_days' => 1,
            'reason' => LeaveReason::Sick,
            'note' => null,
            'status' => LeaveStatus::Waiting,
        ];
    }
}
