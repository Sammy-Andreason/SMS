<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;

/**
 * Takes away a student's leaving day recorded in advance (SaveStudent), while it has not passed: the student simply
 * stays. One transaction, the student row locked first, then the enrolment (SaveStudent's order).
 *
 * A coming-year enrolment the recording closed before it started (Enrolment::closedAhead()) is voided through
 * VoidEnrolment, as ReadmitStudent does on a return, so the student can be enrolled or promoted into that year
 * again; a refusal to void it (a module's gate, Fees' while money hangs on it) refuses the cancel. Fees reads the
 * day from the enrolment, so billing follows by itself; a settlement already made for the day is undone by accounts
 * from Needs attention (Fees' NeedsAttention::readmitted()).
 *
 * Refused (`left_on`, `people.leaving.none_pending`) when the student has no such day, or it has already passed:
 * they have left then, and coming back is ReadmitStudent's.
 */
final readonly class CancelLeavingDay
{
    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private VoidEnrolment $voidEnrolment,
    ) {}

    public function handle(Student $student): void
    {
        $this->current->require();
        $today = $this->clock->today();

        Transactions::run(function () use ($student, $today): void {
            Student::lockForRelatedWrite($student->id);
            $enrolment = Enrolment::query()->where('student_id', $student->id)->leavingAhead()
                ->where('leaving_on', '>=', $today->toDateString())->lockForUpdate()->first();

            if ($enrolment === null) {
                throw new FieldError('left_on', 'people.leaving.none_pending');
            }

            $enrolment->fill(['leaving_on' => null])->save();

            foreach (ReadmitStudent::closedAheadOf($student->id, $enrolment->academicYear)->orderBy('id')->get() as $ahead) {
                $this->voidEnrolment->handle($ahead, $today);
            }
        });
    }
}
