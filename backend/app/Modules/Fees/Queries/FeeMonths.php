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
        // A monthly row covers one month (the template's 12 x 1).
        return array_values(FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('plan', FeePlan::Monthly)
            ->orderBy('covers_from')->get(['id', 'covers_from'])
            ->map(fn (FeePlanInstalment $row): CarbonImmutable => $row->covers_from)->all());
    }
}
