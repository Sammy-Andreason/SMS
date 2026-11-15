<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Calculation\PriceBook;
use App\Modules\Fees\Calculation\PriceVersion;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeSchedulePlanTerm;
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
        $rates = [];
        foreach ($version->terms as $term) {
            /** @var FeeSchedulePlanTerm $term */
            $rates[$term->plan->value] = $term->discount_rate;
        }

        return new PriceVersion(
            CarbonImmutable::parse($version->effective_from->toDateString()),
            array_values($version->lines->map(fn (FeeScheduleLine $line): array => [
                'id' => $line->id, 'head_id' => $line->fee_head_id, 'class_id' => $line->class_id, 'amount' => $line->amount,
            ])->all()),
            $rates,
        );
    }
}
