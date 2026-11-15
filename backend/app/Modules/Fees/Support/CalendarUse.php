<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\School\Models\AcademicYear;

/**
 * Which rows of a year's fee calendar are used: a charge points at them (design 3.3). A used row's dates never
 * change (SaveInstalment), a year with a used row is never recreated (RecreateFeeCalendar), and the screen shows
 * both read-only. One read per year. The freeze trigger on fee_plan_instalments (Queries\Schema\ChargeTriggers) is
 * the backstop, and GenerateDues holds the rows it prices from FOR SHARE, so a row is never moved while a charge is
 * being made from it.
 */
final readonly class CalendarUse
{
    /** @return list<string> the ids of $year's calendar rows a charge points at */
    public function usedRowIds(AcademicYear $year): array
    {
        return array_values(FeePlanInstalment::query()->where('academic_year_id', $year->id)
            ->whereIn('id', FeeCharge::query()->whereNotNull('fee_plan_instalment_id')->select('fee_plan_instalment_id'))
            ->get(['id'])->map(fn (FeePlanInstalment $row): string => $row->id)->all());
    }
}
