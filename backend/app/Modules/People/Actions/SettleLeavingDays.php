<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Database\Transactions;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;

/**
 * Turns every leaving day recorded in advance that has passed into a leaving (SaveStudent's, owner decision O7): the
 * student is left, their enrolment left on that day with its open placement ended then, and their sign-in goes
 * (ReconcilesLogins on the save). Run whenever the school is entered (a request, a job, a command: the listener of
 * Platform's SchoolEntered in PeopleServiceProvider), so from the day after the leaving day the student has left
 * everywhere, with no nightly job. One query when nothing is due.
 *
 * It refuses nothing, whatever happened to the enrolment since the day was recorded: a placement that began after
 * the day ends on its own first day (the enrolment then left on that day, since it cannot end before its placement
 * began), and an enrolment made since for a year that has not started is closed from its first day, as SaveStudent
 * closes one (O13's close). Each student in their own transaction, the student row locked first, then the
 * enrolments, then their placements (SaveStudent's order); the day is read again under the lock, so a day changed or
 * cancelled meanwhile is left alone and a second run does nothing. A student whose settling fails is left as they are
 * (still active, the day kept; SaveStudent refuses to move such a day forward) and tried again at the next entry,
 * while the others are settled. Returns how many students it settled.
 */
final readonly class SettleLeavingDays
{
    public function __construct(private CurrentSchool $current, private SchoolClock $clock, private IdentityBinder $binder) {}

    public function handle(): int
    {
        $this->current->require();
        $today = $this->clock->today()->toDateString();
        $settled = 0;

        foreach (Enrolment::query()->leavingAhead()->where('leaving_on', '<', $today)->orderBy('id')->get(['id', 'student_id']) as $due) {
            // One student who cannot be settled never holds back the others: the failure is caught and reported here,
            // and that student is tried again at the next entry into the school.
            $settled += rescue(fn (): int => Transactions::run(fn (): int => $this->settle($due->id, $due->student_id, $today)), 0);
        }

        return $settled;
    }

    private function settle(string $enrolmentId, string $studentId, string $today): int
    {
        Student::lockForRelatedWrite($studentId);
        $enrolment = Enrolment::query()->whereKey($enrolmentId)->leavingAhead()->where('leaving_on', '<', $today)->lockForUpdate()->first();
        $on = $enrolment?->leaving_on?->toDateString();

        if ($enrolment === null || $on === null) {
            return 0;
        }

        $student = Student::query()->findOrFail($enrolment->student_id);
        $student->fill(['status' => StudentStatus::Left])->save();

        self::close($enrolment, max($on, $enrolment->joined_on->toDateString()));

        foreach (Enrolment::query()->where('student_id', $student->id)->activeInUpcomingYear()->orderBy('id')->lockForUpdate()->get() as $upcoming) {
            self::close($upcoming, max($on, $upcoming->academicYear->starts_on->toDateString(), $upcoming->joined_on->toDateString()));
        }

        $this->binder->contactChanged(SubjectKind::Student, $student->id, null, null, $student->email, $student->phone);

        return 1;
    }

    /** Closes $enrolment as left on $on, or on the first day of an open placement that began later. */
    private static function close(Enrolment $enrolment, string $on): void
    {
        $open = array_values(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->whereNull('ends_on')->lockForUpdate()->get()->all());

        foreach ($open as $placement) {
            $on = max($on, $placement->starts_on->toDateString());
        }

        SaveStudent::close($enrolment, $open, $on);
    }
}
