<?php

declare(strict_types=1);

namespace App\Platform\Support;

/**
 * The ageing columns of what is owed (design 8.1: not due, 1 to 30, 31 to 60, 61 to 90 and over 90 days): one list of
 * bounds, which Fees' outstanding by class (Queries\OutstandingAgeing) and Payables' ageing (Calculation\Ageing) both
 * read, so the two reports age alike.
 */
final class AgeingBuckets
{
    /** The upper bounds, in days late, of the buckets between not due and the last. */
    public const array BOUNDS = [30, 60, 90];

    /** The buckets, in order: not due, then BOUNDS' ("1_30", "31_60", "61_90"), then over the last ("over_90"). */
    public const array KEYS = ['not_due', '1_30', '31_60', '61_90', 'over_90'];

    /** The bucket of something $daysLate days late (nothing or less is not due). */
    public static function of(int $daysLate): string
    {
        if ($daysLate <= 0) {
            return 'not_due';
        }
        $lower = 1;
        foreach (self::BOUNDS as $upper) {
            if ($daysLate <= $upper) {
                return $lower.'_'.$upper;
            }
            $lower = $upper + 1;
        }

        return 'over_'.self::BOUNDS[array_key_last(self::BOUNDS)];
    }
}
