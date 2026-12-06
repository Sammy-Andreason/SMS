<?php

declare(strict_types=1);

namespace App\Platform\Support;

/**
 * The ageing columns of what is owed (design 8.1: not due, 1 to 30, 31 to 60, 61 to 90 and over 90 days): one list of
 * bounds, from which every bucket's name is made, so Fees' outstanding by class (Queries\OutstandingAgeing) and
 * Payables' ageing (Calculation\Ageing) age alike and their columns cannot drift from the bounds.
 */
final class AgeingBuckets
{
    /** The upper bounds, in days late, of the buckets between not due and the last. */
    public const array BOUNDS = [30, 60, 90];

    /** The bucket of what is not yet late. */
    public const string NOT_DUE = 'not_due';

    /**
     * The buckets, in order: not due, then one per bound ("1_30", "31_60", "61_90"), then over the last ("over_90").
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        $keys = [self::NOT_DUE];
        $lower = 1;
        foreach (self::BOUNDS as $upper) {
            $keys[] = $lower.'_'.$upper;
            $lower = $upper + 1;
        }
        $keys[] = self::over();

        return $keys;
    }

    /** The bucket of something $daysLate days late (nothing or less is not due). */
    public static function of(int $daysLate): string
    {
        if ($daysLate <= 0) {
            return self::NOT_DUE;
        }
        $lower = 1;
        foreach (self::BOUNDS as $upper) {
            if ($daysLate <= $upper) {
                return $lower.'_'.$upper;
            }
            $lower = $upper + 1;
        }

        return self::over();
    }

    /** The last bucket: over the last bound ("over_90"). */
    public static function over(): string
    {
        return 'over_'.self::BOUNDS[array_key_last(self::BOUNDS)];
    }
}
