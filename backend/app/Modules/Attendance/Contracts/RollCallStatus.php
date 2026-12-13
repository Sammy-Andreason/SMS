<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Contracts;

use Carbon\CarbonImmutable;

/**
 * The morning roll call of a day in the current school, for other modules (S47; part 3's principal's today and its
 * "remind"): plain values only. The sections are the current year's, not void, in the classes' order. Bound in
 * AttendanceServiceProvider.
 */
interface RollCallStatus
{
    /**
     * The sections with no morning roll call on $date; none when $date is not a school day.
     *
     * @return list<string> section ids
     */
    public function missingOn(CarbonImmutable $date): array;

    /**
     * Every section's roll call on $date: who takes it, and whether, when and by whom it was taken.
     *
     * @return list<SectionRollCall>
     */
    public function forDay(CarbonImmutable $date): array;

    /**
     * That day's morning marks by status (students placed in the section that day); all 0 when $date is not a school
     * day.
     *
     * @return array{present: int, absent: int, leave: int}
     */
    public function studentCounts(CarbonImmutable $date): array;
}
