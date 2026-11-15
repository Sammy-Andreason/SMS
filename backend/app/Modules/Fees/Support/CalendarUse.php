<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\School\Models\AcademicYear;

/**
 * Which rows of a year's fee calendar are used: a charge points at them (design 3.3). A used row's dates never
 * change (SaveInstalment), a year with a used row is never recreated (RecreateFeeCalendar), and the screen shows
 * both read-only. One read per year. Charges arrive in C5b, which makes it read fee_charges (and adds the freeze
 * trigger as the backstop); until then no row can be used.
 */
final readonly class CalendarUse
{
    /** @return list<string> the ids of $year's calendar rows a charge points at */
    public function usedRowIds(AcademicYear $year): array
    {
        return [];
    }
}
