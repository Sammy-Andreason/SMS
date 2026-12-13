<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Contracts;

use Carbon\CarbonImmutable;

/**
 * Who takes a section's morning roll call on a day, for other modules (S47): the class facilitator unless away, else
 * the principal. Bound in AttendanceServiceProvider.
 */
interface RollCallTakers
{
    /** The staff id taking $sectionId's roll call on $date; null for an unknown section, or when nobody can. */
    public function takerOf(string $sectionId, CarbonImmutable $date): ?string;

    /**
     * The current-year, not void sections whose roll call $staffId takes on $date, in the classes' order.
     *
     * @return list<string> section ids
     */
    public function sectionIdsOf(string $staffId, CarbonImmutable $date): array;
}
