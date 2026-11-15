<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\School\Models\AcademicYear;

/**
 * Whether the fee calendar is used: a charge points at a row (design 3.3). A used row's dates never change
 * (SaveInstalment), and a year with a used row is never recreated (RecreateFeeCalendar); the screen shows both
 * read-only. Charges arrive in C5b, which makes these read fee_charges (and adds the freeze trigger as the
 * backstop); until then no row can be used.
 */
final readonly class CalendarUse
{
    public function rowIsUsed(FeePlanInstalment $row): bool
    {
        return false;
    }

    public function yearIsUsed(AcademicYear $year): bool
    {
        return false;
    }
}
