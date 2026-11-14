<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\School\AcademicYearStatus;
use Illuminate\Support\Collection;

/**
 * The enrolment a section change applies to, for the change-section screen and the student page's link to it: the
 * student's active enrolment with an open placement, the current year's first, else the one of the latest year.
 */
final class ChangeableEnrolment
{
    public static function of(string $studentId): ?Enrolment
    {
        return self::among(Enrolment::query()->where('student_id', $studentId)->with(['academicYear', 'placements'])->get());
    }

    /**
     * The rule, over a student's enrolments already loaded (with their year and placements).
     *
     * @param  Collection<int, Enrolment>  $enrolments
     */
    public static function among(Collection $enrolments): ?Enrolment
    {
        $open = $enrolments
            ->filter(fn (Enrolment $enrolment): bool => $enrolment->status === EnrolmentStatus::Active
                && $enrolment->placements->contains(fn (EnrolmentPlacement $placement): bool => $placement->ends_on === null))
            ->sortByDesc(fn (Enrolment $enrolment): string => $enrolment->academicYear->starts_on->toDateString());

        return $open->first(fn (Enrolment $enrolment): bool => $enrolment->academicYear->status === AcademicYearStatus::Current)
            ?? $open->first();
    }
}
