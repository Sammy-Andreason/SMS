<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Enrols a student of the current school for the section's academic year, in the section's class, from $on (the
 * school's today by default), with an open placement in the section. One transaction. A student has one enrolment
 * per year: a second is refused with a FieldError (a DomainException), and the database's unique index is the
 * backstop when two enrolments race.
 */
final readonly class EnrolStudent
{
    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
    ) {}

    public function handle(Student $student, Section $section, ?CarbonImmutable $on = null): Enrolment
    {
        $this->current->require();
        $on ??= $this->clock->today();

        try {
            return DB::transaction(function () use ($student, $section, $on): Enrolment {
                if (Enrolment::query()->where('student_id', $student->id)->where('academic_year_id', $section->academic_year_id)->exists()) {
                    throw new FieldError('section_id', 'people.enrolment.already_enrolled');
                }

                $enrolment = Enrolment::query()->create([
                    'student_id' => $student->id,
                    'academic_year_id' => $section->academic_year_id,
                    'class_id' => $section->class_id,
                    'status' => EnrolmentStatus::Active,
                    'joined_on' => $on->toDateString(),
                ]);

                EnrolmentPlacement::query()->create([
                    'enrolment_id' => $enrolment->id,
                    'section_id' => $section->id,
                    'starts_on' => $on->toDateString(),
                ]);

                return $enrolment;
            });
        } catch (UniqueConstraintViolationException) {
            throw new FieldError('section_id', 'people.enrolment.already_enrolled');
        }
    }
}
