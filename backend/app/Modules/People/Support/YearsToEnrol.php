<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\AcademicYear;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The years a student can be enrolled in from the "Enrol in a year" screen (O24): the current year and the upcoming
 * ones (every year that is not closed), earliest first. free() keeps those in which the student has no enrolment
 * that is not void (O12): the student page offers the screen only while there is one (hasFree()), and the screen
 * chooses the first of them unless told otherwise. EnrolStudent decides; this only says where to look.
 */
final class YearsToEnrol
{
    /** @return Collection<int, AcademicYear> */
    public static function all(): Collection
    {
        return AcademicYear::query()->open()->orderBy('starts_on')->get();
    }

    /** @return Collection<int, AcademicYear> */
    public static function free(string $studentId): Collection
    {
        return self::freeQuery($studentId)->get();
    }

    public static function hasFree(string $studentId): bool
    {
        return self::freeQuery($studentId)->exists();
    }

    /** @return Builder<AcademicYear> */
    private static function freeQuery(string $studentId): Builder
    {
        return AcademicYear::query()->open()
            ->whereNotIn('id', Enrolment::query()->where('student_id', $studentId)->where('status', '!=', EnrolmentStatus::Void)->select('academic_year_id'))
            ->orderBy('starts_on');
    }
}
