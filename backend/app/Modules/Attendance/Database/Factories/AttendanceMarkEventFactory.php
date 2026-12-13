<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * An applied absent mark sent now, in a new session, of a new enrolment, by a new staff member, unless given them.
 *
 * @extends Factory<AttendanceMarkEvent>
 */
class AttendanceMarkEventFactory extends Factory
{
    protected $model = AttendanceMarkEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'session_id' => AttendanceSession::factory(),
            'enrolment_id' => Enrolment::factory(),
            'status' => MarkStatus::Absent,
            'left_at_period' => null,
            'recorded_by_staff_id' => Staff::factory(),
            'device_id' => (string) Str::uuid(),
            'recorded_at_device' => now(),
            'device_sent_at' => now(),
            'received_at' => now(),
            'effective_recorded_at' => now(),
            'outcome' => EventOutcome::Applied,
        ];
    }
}
