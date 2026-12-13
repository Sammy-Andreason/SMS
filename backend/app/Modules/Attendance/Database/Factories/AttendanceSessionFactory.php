<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\SessionKind;
use App\Modules\People\Models\Staff;
use App\Modules\School\Models\Section;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A morning roll call on 4 May 2026, of a new section (and its year) unless given one, taken by a new staff member.
 *
 * @extends Factory<AttendanceSession>
 */
class AttendanceSessionFactory extends Factory
{
    protected $model = AttendanceSession::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'section_id' => Section::factory(),
            'academic_year_id' => fn (array $attributes): string => Section::query()->findOrFail(is_string($attributes['section_id'] ?? null) ? $attributes['section_id'] : '')->academic_year_id,
            'attendance_date' => '2026-05-04',
            'kind' => SessionKind::Morning,
            'period_no' => null,
            'subject_id' => null,
            'taken_by_staff_id' => Staff::factory(),
            'roster_count' => 0,
            'present_count' => 0,
            'completed_at' => now(),
        ];
    }
}
