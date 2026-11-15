<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\School\Models\AcademicYear;
use Carbon\CarbonImmutable;

/**
 * The months an academic year's monthly plan covers, from its fee calendar (C4 builds billing periods from them):
 * the first of each, in order. None before the year's calendar is made, so nothing can be billed until it is.
 */
final class FeeMonths
{
    /** @return list<CarbonImmutable> */
    public static function forYear(AcademicYear $year): array
    {
        $months = [];
        $rows = FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('plan', FeePlan::Monthly)->orderBy('covers_from')->get();
        foreach ($rows as $row) {
            $month = CarbonImmutable::parse($row->covers_from->toDateString());
            $to = CarbonImmutable::parse($row->covers_to->toDateString());
            for (; $month->lessThanOrEqualTo($to); $month = $month->addMonth()) {
                $months[] = $month;
            }
        }

        return $months;
    }
}
