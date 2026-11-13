<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the student, year and class in the current school unless given them. Joins on the year's first day.
 *
 * @extends Factory<Enrolment>
 */
class EnrolmentFactory extends Factory
{
    protected $model = Enrolment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => Student::factory(),
            'academic_year_id' => AcademicYear::factory(),
            'class_id' => SchoolClass::factory(),
            'roll_no' => null,
            'status' => EnrolmentStatus::Active,
            'joined_on' => fn (array $attributes): string => is_string($attributes['academic_year_id'] ?? null)
                ? (AcademicYear::query()->findOrFail($attributes['academic_year_id'])->starts_on->toDateString())
                : '2026-03-01',
            'left_on' => null,
        ];
    }
}
