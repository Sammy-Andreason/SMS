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
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Re-admits a student who left and came back (owner decision O14; permission people.student.readmit, the school
 * admin's alone), into section $to of the current year from $on (the school's today by default), keeping the
 * history: the leaving stays on record as the gap between placements and in the audit trail. One transaction.
 *
 *  - The student's enrolment for $to's year was closed by the leaving (left): it is active again, with no leaving
 *    date, in the same class, and a new placement in $to starts on $on. Another class is refused; a class change
 *    is ChangeClass's, and only once the student is back.
 *  - The student has no enrolment that year that is not void: a fresh enrolment through EnrolStudent.
 *  - Any other enrolment that year (still active, or completed) is refused.
 * Then the student is active again; saving the status reconciles their login bindings (ReconcilesLogins), so a
 * student with login_enabled can sign in again.
 *
 * Refused with a FieldError before any write:
 *  - student_id: the student, as stored, has not left;
 *  - section_id: $to is void, is not of the current year, or is of another class than the year's enrolment;
 *  - on: $on is outside $to's year, or not after the day the student's last placement ended (placements of void
 *    enrolments do not count: they were mistakes).
 *
 * The student row is locked first, then the enrolment and its placements (EnrolStudent's and SaveStudent's
 * order), and $to is read again under a share lock as the other placing Actions do.
 */
final readonly class ReadmitStudent
{
    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private EnrolStudent $enrol,
    ) {}

    public function handle(Student $student, Section $to, ?CarbonImmutable $on = null): Enrolment
    {
        $this->current->require();
        $on ??= $this->clock->today();
        $day = $on->toDateString();

        return DB::transaction(function () use ($student, $to, $on, $day): Enrolment {
            $fresh = Student::query()->whereKey($student->id)->lockForUpdate()->first();

            if ($fresh === null || $fresh->status !== StudentStatus::Left) {
                throw new FieldError('student_id', 'people.readmission.not_left');
            }

            $to = PlacementTarget::lock($to);
            $year = AcademicYear::query()->findOrFail($to->academic_year_id);

            if ($year->status !== AcademicYearStatus::Current) {
                throw new FieldError('section_id', 'people.readmission.not_current_year');
            }

            if ($day < $year->starts_on->toDateString() || $day > $year->ends_on->toDateString()) {
                throw new FieldError('on', 'people.readmission.outside_year');
            }

            $lastEnded = EnrolmentPlacement::query()
                ->whereHas('enrolment', fn (Builder $enrolment) => $enrolment->where('student_id', $fresh->id)->where('status', '!=', EnrolmentStatus::Void))
                ->max('ends_on');

            if (is_string($lastEnded) && $day <= substr($lastEnded, 0, 10)) {
                throw new FieldError('on', 'people.readmission.too_early');
            }

            $enrolment = Enrolment::query()
                ->where('student_id', $fresh->id)
                ->where('academic_year_id', $year->id)
                ->where('status', '!=', EnrolmentStatus::Void)
                ->lockForUpdate()
                ->first();

            if ($enrolment !== null && $enrolment->status !== EnrolmentStatus::Left) {
                throw new FieldError('section_id', 'people.readmission.enrolment_not_left');
            }

            if ($enrolment !== null && $enrolment->class_id !== $to->class_id) {
                throw new FieldError('section_id', 'people.readmission.other_class');
            }

            // Active first: EnrolStudent refuses a student who has left. The save reconciles the login bindings.
            $fresh->status = StudentStatus::Active;
            $fresh->save();
            $student->setRawAttributes($fresh->getAttributes(), true);

            if ($enrolment === null) {
                return $this->enrol->handle($fresh, $to, $on);
            }

            $enrolment->fill(['status' => EnrolmentStatus::Active, 'left_on' => null])->save();

            EnrolmentPlacement::query()->create([
                'enrolment_id' => $enrolment->id,
                'section_id' => $to->id,
                'starts_on' => $day,
            ]);

            return $enrolment;
        });
    }
}
