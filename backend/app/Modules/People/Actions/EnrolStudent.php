<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\People\Support\PlacementTarget;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Enrols a student of the current school for the section's academic year, in the section's class, from $on (the
 * school's today by default; it must fall within that year, else FieldError on joined_on), with an open placement
 * in the section. One transaction. A student has one enrolment
 * per year among those that are not void: a second is refused with a FieldError (a DomainException), and the
 * database's partial unique index is the backstop when two enrolments race. A voided section is refused
 * (FieldError on section_id, decided on the section as stored), and so is a section of a closed year, for
 * everyone (FieldError on section_id; the year read again under a share lock). A student who has left is refused (FieldError on student_id); the student
 * row is read again under a share lock, so a leaving saved at the same moment is either seen here or closes this
 * enrolment itself.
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
            return Transactions::run(function () use ($student, $section, $on): Enrolment {
                // A share lock: it waits for a save of the student, and does not block the foreign-key locks
                // PromoteYear's inserts take on student rows.
                if (Student::query()->whereKey($student->id)->sharedLock()->first()?->status !== StudentStatus::Active) {
                    throw new FieldError('student_id', 'people.enrolment.student_left');
                }

                $section = PlacementTarget::lock($section);
                // A share lock: a year being closed at the same moment (MakeYearCurrent locks it for update) is
                // waited for, then seen. A closed year takes no enrolments, whoever asks (unlike O18's section changes).
                $year = AcademicYear::query()->whereKey($section->academic_year_id)->sharedLock()->firstOrFail();

                if ($year->status === AcademicYearStatus::Closed) {
                    throw new FieldError('section_id', 'people.enrolment.year_closed');
                }

                if (! $year->contains($on)) {
                    throw new FieldError('joined_on', 'people.enrolment.date_outside_year');
                }

                if (Enrolment::query()->where('student_id', $student->id)->where('academic_year_id', $section->academic_year_id)->where('status', '!=', EnrolmentStatus::Void)->exists()) {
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
