<?php

declare(strict_types=1);

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\School\AcademicYearStatus;
use App\Platform\Audit\AuditContext;
use App\Platform\Tenancy\EverySchool;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Each school runs in its own CurrentSchool::run and transaction, which a migration transaction would refuse. */
    public $withinTransaction = false;

    /**
     * Students marked as left before a leaving day could be recorded in advance, whose day has still not come, in
     * every school: each is still attending, so they are active again, their enrolment of the current year active
     * with its placement open again, and the day kept in advance (`leaving_on`, 000001), as if it were recorded today.
     * A day after the year's last day is no longer a leaving day at all (a student who finishes the year has not left
     * during it): that student is simply active, with no day kept. Saving the student gives a student who may sign in
     * their sign-in back. Nothing of fees is written: Fees reads the day from the enrolment.
     *
     * Through the models, so each change is audited, as the system. Idempotent: once run, no left enrolment of a
     * current year has a day still to come. A coming-year enrolment the old leaving closed is left as it is (the
     * office enrols the student in that year again if they stay).
     */
    public function up(): void
    {
        EverySchool::each(fn () => AuditContext::asSystem(function (): void {
            $today = app(SchoolClock::class)->today()->toDateString();

            $ahead = Enrolment::query()->where('status', EnrolmentStatus::Left)->where('left_on', '>', $today)
                ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Current))
                ->whereHas('student', fn (Builder $student) => $student->where('status', StudentStatus::Left))
                ->with('academicYear')->orderBy('id')->get();

            foreach ($ahead as $enrolment) {
                $day = $enrolment->left_on?->toDateString();
                $withinYear = $day !== null && $day <= $enrolment->academicYear->ends_on->toDateString();

                foreach (EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->whereDate('ends_on', (string) $day)->get() as $placement) {
                    $placement->fill(['ends_on' => null])->save();
                }
                $enrolment->fill(['status' => EnrolmentStatus::Active, 'left_on' => null, 'leaving_on' => $withinYear ? $day : null])->save();

                $student = Student::query()->findOrFail($enrolment->student_id);
                $student->fill(['status' => StudentStatus::Active])->save();
            }
        }));
    }

    public function down(): void
    {
        // Nothing: the students are where a leaving day recorded in advance would have put them.
    }
};
