<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Support\FeeEnrolmentView;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;

/**
 * The student fees page's read side (design 7.1): each of the student's enrolments that is not void, newest year
 * first, with its year, class and fee side (Support\FeeEnrolmentView: billing period, plan history, own heads, or
 * the defaults while it has no fee enrolment). C5b adds the charges, C7a the payments, C12 the balance.
 */
final class StudentFeeSummary
{
    /**
     * @return list<array{enrolment: Enrolment, fees: FeeEnrolmentView}>
     */
    public static function forStudent(Student $student): array
    {
        $enrolments = Enrolment::query()->where('student_id', $student->id)->where('status', '!=', EnrolmentStatus::Void)
            ->with(['student', 'academicYear', 'schoolClass'])->get()
            ->sortByDesc(fn (Enrolment $enrolment): string => $enrolment->academicYear->starts_on->toDateString());

        // One read of the fee side for every year, then back in year order.
        $rows = FeeSetupRows::rows($enrolments->all());

        return array_values(array_map(fn (Enrolment $enrolment): array => $rows[$enrolment->id], $enrolments->all()));
    }
}
