<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;

/**
 * A student's newest enrolment not void: the one a payment for a student with no fee enrolment, and an opening
 * balance, go on unless another is named (RecordPayment, C15). Newest by its year's start, then by the day joined,
 * then by id (review N2: a re-admission in one year has two).
 */
final class NewestEnrolments
{
    /** The student's newest enrolment not void, or null. */
    public static function of(string $studentId): ?Enrolment
    {
        return self::forStudents([$studentId])[$studentId] ?? null;
    }

    /**
     * Each of $studentIds' newest enrolment not void (its id and status), by student id; a student with none is left out.
     *
     * @param  list<string>  $studentIds
     * @return array<string, Enrolment>
     */
    public static function forStudents(array $studentIds): array
    {
        $newest = [];
        if ($studentIds === []) {
            return $newest;
        }
        $rows = Enrolment::query()->whereIn('enrolments.student_id', $studentIds)->where('enrolments.status', '<>', EnrolmentStatus::Void->value)
            ->join('academic_years', 'academic_years.id', '=', 'enrolments.academic_year_id')
            ->orderBy('enrolments.student_id')->orderByDesc('academic_years.starts_on')->orderByDesc('enrolments.joined_on')->orderByDesc('enrolments.id')
            ->get(['enrolments.id', 'enrolments.student_id', 'enrolments.status']);
        foreach ($rows as $enrolment) {
            $newest[$enrolment->student_id] ??= $enrolment;
        }

        return $newest;
    }
}
