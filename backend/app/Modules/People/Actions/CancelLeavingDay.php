<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Contracts\LeavingDayWatcher;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * Takes away a student's leaving day recorded in advance (SaveStudent), while it has not passed: the student simply
 * stays. One transaction, the student row locked first, then the enrolment (SaveStudent's order).
 *
 * A coming-year enrolment the recording closed before it started (Enrolment::closedAhead()) is voided through
 * VoidEnrolment, as ReadmitStudent does on a return, so the student can be enrolled or promoted into that year
 * again; a refusal to void it (a module's gate, Fees' while money hangs on it) refuses the cancel. The
 * LeavingDayWatcher is told the day that went (Fees undoes a settlement made for it).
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
        private LeavingDayWatcher $watcher,
    ) {}

    public function handle(Student $student): void
    {
        $this->current->require();
        $today = $this->clock->today();

        Transactions::run(function () use ($student, $today): void {
            Student::lockForRelatedWrite($student->id);
            $enrolment = Enrolment::query()->where('student_id', $student->id)->leavingAhead()
                ->where('leaving_on', '>=', $today->toDateString())->lockForUpdate()->first();
            $was = $enrolment?->leaving_on;

            if ($enrolment === null || $was === null) {
                throw new FieldError('left_on', 'people.leaving.none_pending');
            }

            $enrolment->fill(['leaving_on' => null])->save();

            foreach (ReadmitStudent::closedAheadOf($student->id, $enrolment->academicYear)->orderBy('id')->get() as $ahead) {
                $this->voidEnrolment->handle($ahead, $today);
            }

            $this->watcher->moved($enrolment, CarbonImmutable::parse($was->toDateString()));
        });
    }
}
