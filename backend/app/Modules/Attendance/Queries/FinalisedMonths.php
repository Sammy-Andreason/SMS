<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use Carbon\CarbonImmutable;

/**
 * Which months' attendance the current school has finalised (ARCH 6.2: an event in one is held for review). Part 1
 * has none until B7 makes months finalisable; B7 replaces only the body of contains(). Not final, so the sync tests
 * can stand in for a finalised month until then (Tests\Support\AttendanceSync::finalised).
 */
class FinalisedMonths
{
    /** Whether $date's month is finalised. */
    public function contains(CarbonImmutable $date): bool
    {
        return false;
    }
}
