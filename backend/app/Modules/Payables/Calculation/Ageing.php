<?php

declare(strict_types=1);

namespace App\Modules\Payables\Calculation;

use App\Platform\Support\AgeingBuckets;
use Carbon\CarbonImmutable;

/**
 * How late a bill is (design 8.1, "ageing"; plan E5): by the days from its due day to $asOf, in the buckets the fee
 * ageing uses too (Platform\Support\AgeingBuckets). Due on $asOf or later is not due. No grace days: a supplier's due
 * day is the day.
 */
final class Ageing
{
    /**
     * The buckets, in order, named from the shared bounds.
     *
     * @return list<string>
     */
    public static function buckets(): array
    {
        return AgeingBuckets::keys();
    }

    public static function bucket(CarbonImmutable $dueOn, CarbonImmutable $asOf): string
    {
        return AgeingBuckets::of((int) $dueOn->startOfDay()->diffInDays($asOf->startOfDay(), false));
    }
}
