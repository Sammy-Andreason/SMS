<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Calculation\PriceBook;
use App\Modules\Fees\Calculation\PriceVersion;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\ScheduleStatus;
use Carbon\CarbonImmutable;

/** Loads an academic year's published schedule versions into a PriceBook (design 3.3); drafts never price anything. */
final class SchedulePrices
{
    public static function forYear(string $academicYearId): PriceBook
    {
        $versions = FeeScheduleVersion::query()
            ->where('academic_year_id', $academicYearId)
            ->where('status', ScheduleStatus::Published)
            ->with(['lines', 'terms'])
            ->get();

        return new PriceBook(array_values($versions->map(fn (FeeScheduleVersion $version): PriceVersion => self::version($version))->all()));
    }

    public static function version(FeeScheduleVersion $version): PriceVersion
    {
        return new PriceVersion(CarbonImmutable::parse($version->effective_from->toDateString()), $version->priceLines(), $version->rates(), $version->payBy());
    }
}
