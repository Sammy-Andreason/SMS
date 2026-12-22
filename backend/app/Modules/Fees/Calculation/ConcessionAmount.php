<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\ConcessionMethod;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * How much one concession takes off one new charge (design 3.5, D11, D13), pure: nothing unless the concession is on
 * the charge's head and in force for the charge's first month. Then a percent concession is that share of the
 * charge (its amount after any plan discount), rounded once (D2); a fixed one is its amount for each month the charge
 * covers within the concession's months, and nothing on a charge with no months (a once charge: "per month" has
 * nothing to count). Never more than the charge; nothing when it comes to nothing.
 *
 * A fixed one counts no month in $given (firsts of month, Y-m-d): the months another charge already carries this
 * concession for, so a second charge for a month never gives the month's amount twice (full test fix review I1; a
 * charge added by hand, AddAdHocCharge). A percentage is a share of this charge's own amount, whatever was given.
 */
final class ConcessionAmount
{
    /** @param  list<string>  $given */
    public static function for(FeeConcessionFacts $concession, ExpectedCharge $charge, RoundingMode $mode, array $given = []): ?Money
    {
        if ($concession->headId !== $charge->headId || ! self::inForce($concession, $charge)) {
            return null;
        }

        $amount = match ($concession->method) {
            ConcessionMethod::Percent => $charge->amount->percentage($concession->rate ?? '0', $mode),
            ConcessionMethod::FixedPerMonth => self::fixed($concession, $charge, $given),
        };

        return $amount->isPositive() ? $amount->min($charge->amount) : null;
    }

    /** In force for the charge's first month: started on or before it, and not ended before it. */
    private static function inForce(FeeConcessionFacts $concession, ExpectedCharge $charge): bool
    {
        return ! $concession->fromMonth->greaterThan($charge->coversFrom)
            && ($concession->toMonth === null || ! $concession->toMonth->lessThan($charge->coversFrom));
    }

    /**
     * The fixed amount for each month of the charge up to the concession's last month that is not in $given (none on a
     * charge with no months).
     *
     * @param  list<string>  $given
     */
    private static function fixed(FeeConcessionFacts $concession, ExpectedCharge $charge, array $given): Money
    {
        if ($charge->months === null) {
            return Money::zero();
        }
        $last = $concession->toMonth === null ? $charge->coversTo : min($concession->toMonth, $charge->coversTo);

        $months = array_filter(MonthRange::monthsBetween($charge->coversFrom, $last), fn (CarbonImmutable $month): bool => ! in_array($month->toDateString(), $given, true));

        return ($concession->amount ?? Money::zero())->times(count($months));
    }
}
