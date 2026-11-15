<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\School\Models\AcademicYear;
use Carbon\CarbonImmutable;

/**
 * An academic year's fee months (ruling R4, D3): twelve, from the month the year starts in (the pilot's March to
 * February), whatever the year's own last day, so the January and February instalments belong to the year that
 * began the March before. A schedule version takes effect from one of them (PublishSchedule).
 */
final class FeeYear
{
    public const int MONTHS = 12;

    /** @return list<CarbonImmutable> the first of each fee month, in order */
    public static function months(AcademicYear $year): array
    {
        $first = self::firstMonth($year);

        return array_map(fn (int $offset): CarbonImmutable => $first->addMonths($offset), range(0, self::MONTHS - 1));
    }

    public static function firstMonth(AcademicYear $year): CarbonImmutable
    {
        return CarbonImmutable::parse($year->starts_on->toDateString())->startOfMonth();
    }

    /** Whether $month is the first of one of the year's fee months. */
    public static function isFeeMonth(AcademicYear $year, CarbonImmutable $month): bool
    {
        $first = self::firstMonth($year);
        $offset = ($month->year - $first->year) * self::MONTHS + $month->month - $first->month;

        return $month->day === 1 && $offset >= 0 && $offset < self::MONTHS;
    }
}
