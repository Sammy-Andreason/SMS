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
use Symfony\Component\Console\Output\ConsoleOutput;

return new class extends Migration
{
    /** Each school runs in its own CurrentSchool::run and transaction, which a migration transaction would refuse. */
    public $withinTransaction = false;

    /**
     * How many students each school had with a leaving day after its year's last day, left as they are (up()).
     *
     * @var list<int>
     */
    public array $leftAlone = [];

    /**
     * Students marked as left before a leaving day could be recorded in advance, whose day has still not come but
     * falls within the current year, in every school: each is still attending, so they are active again, their
     * enrolment of the current year active with its placement open again, and the day kept in advance (`leaving_on`,
     * 000001), as if it were recorded today. A coming-year enrolment the old leaving closed stays closed, as when a
     * day is recorded in advance today (cancelling the day voids it, CancelLeavingDay). Saving the student gives a
     * student who may sign in their sign-in back. Nothing of fees is written: Fees reads the day from the enrolment.
     *
     * A student whose stored day is after the year's last day is not touched at all (whole-feature review I3): they
     * stay left, the day and any closed coming-year enrolment as they are, which is what the office recorded between
     * two years. Only their number is printed, per school and with no name, so the office can look at them.
     *
     * Through the models, so each change is audited, as the system. Idempotent: once run, no left enrolment of a
     * current year has a day still to come within the year.
     */
    public function up(): void
    {
        /** @var list<int> $counts */
        $counts = [];

        EverySchool::each(function () use (&$counts): void {
            AuditContext::asSystem(function () use (&$counts): void {
                $today = app(SchoolClock::class)->today()->toDateString();

                $stillToCome = Enrolment::query()->where('status', EnrolmentStatus::Left)->where('left_on', '>', $today)
                    ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Current))
                    ->whereHas('student', fn (Builder $student) => $student->where('status', StudentStatus::Left))
                    ->with('academicYear')->orderBy('id')->get();
                $afterYear = 0;

                foreach ($stillToCome as $enrolment) {
                    $day = (string) $enrolment->left_on?->toDateString();
                    if ($day > $enrolment->academicYear->ends_on->toDateString()) {
                        $afterYear++;

                        continue;
                    }

                    foreach (EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->whereDate('ends_on', $day)->get() as $placement) {
                        $placement->fill(['ends_on' => null])->save();
                    }
                    $enrolment->fill(['status' => EnrolmentStatus::Active, 'left_on' => null, 'leaving_on' => $day])->save();

                    $student = Student::query()->findOrFail($enrolment->student_id);
                    $student->fill(['status' => StudentStatus::Active])->save();
                }

                $counts[] = $afterYear;
            });
        });

        $this->leftAlone = $counts;
        $kept = array_values(array_filter($counts));
        if ($kept !== [] && ! app()->runningUnitTests()) {
            (new ConsoleOutput)->writeln('  Left as they are, a leaving day after the year\'s last day: '.implode(', ', $kept).' student(s), one figure per school that has any.');
        }
    }

    public function down(): void
    {
        // Nothing: the students are where a leaving day recorded in advance would have put them.
    }
};
