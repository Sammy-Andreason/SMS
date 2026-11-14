<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\AcademicYearStatus;

/**
 * The enrolment a section change applies to, for the change-section screen and the student page's link to it: the
 * student's active enrolment with an open placement, the current year's first, else the one of the latest year.
 */
final class ChangeableEnrolment
{
    public static function of(string $studentId): ?Enrolment
    {
        $enrolments = Enrolment::query()
            ->where('student_id', $studentId)
            ->where('status', EnrolmentStatus::Active)
            ->whereHas('currentPlacement')
            ->with('academicYear')
            ->get()
            ->sortByDesc(fn (Enrolment $enrolment): string => $enrolment->academicYear->starts_on->toDateString());

        return $enrolments->first(fn (Enrolment $enrolment): bool => $enrolment->academicYear->status === AcademicYearStatus::Current)
            ?? $enrolments->first();
    }
}
