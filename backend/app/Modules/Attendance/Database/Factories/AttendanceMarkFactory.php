<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\People\Models\Enrolment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A default present mark (no event) in a new session, of a new enrolment, unless given them.
 *
 * @extends Factory<AttendanceMark>
 */
class AttendanceMarkFactory extends Factory
{
    protected $model = AttendanceMark::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'session_id' => AttendanceSession::factory(),
            'enrolment_id' => Enrolment::factory(),
            'status' => MarkStatus::Present,
            'left_at_period' => null,
            'winning_event_id' => null,
            'change_seq' => 1,
        ];
    }
}
