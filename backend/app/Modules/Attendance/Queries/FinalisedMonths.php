<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\Attendance\Models\MonthFinalisation;
use Carbon\CarbonImmutable;

/**
 * Which months' attendance the current school has finalised (ARCH 6.2: an event in one is held for review). The
 * months are B7's (FinaliseMonth). A push reads it under the attendance counter lock, which FinaliseMonth takes too,
 * so no month is finalised while a push runs. Not final, so a test can stand in for a finalised month
 * (Tests\Support\AttendanceSync::finalised).
 */
class FinalisedMonths
{
    /** Whether $date's month is finalised. */
    public function contains(CarbonImmutable $date): bool
    {
        return MonthFinalisation::isFinalised($date);
    }
}
