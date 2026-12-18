<?php

declare(strict_types=1);

namespace App\Modules\Leave\Contracts;

use Carbon\CarbonImmutable;

/**
 * Whether a staff member is away on a day (plan D2, T35), for Attendance's roll call: away hands a class facilitator's
 * sections to the principal. Bound in LeaveServiceProvider.
 */
interface StaffAway
{
    /**
     * True when approved full-day leave covers $date, or the office marked the day as leave; never on a day marked
     * present (checked in or marked by the office, T32). A half day of leave and an absent mark are not away.
     */
    public function isAwayOn(string $staffId, CarbonImmutable $date): bool;
}
