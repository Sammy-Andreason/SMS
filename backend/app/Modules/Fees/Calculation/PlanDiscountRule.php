<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Money\Money;

/**
 * Whether a charge has earned its plan discount (pilot plan F2.2; spec 6.1; rulings R28, R32), pure: the one
 * statement of the rule, which OpenCharge::openFor() (what in-time money may still place on the charge) and
 * Actions\SettlePlanDiscount (whether the discount should be in force) both ask; neither restates a condition.
 *
 * The net price is the charge's amount less its concessions in force less the offer. In-time money is what is
 * allocated in force on the charge from payments received on or before the offer's last day.
 */
final class PlanDiscountRule
{
    /** The charge's amount less its concessions in force less the offer (below nothing only if the concessions grew past it). */
    public static function netPrice(Money $amount, Money $concessions, Money $offer): Money
    {
        return $amount->minusAllowingNegative($concessions)->minusAllowingNegative($offer);
    }

    /**
     * What money received in time may still place on the charge (R28): the net price less the in-time money already on
     * it, never below nothing. The rest of such money is held in advance, so the discount always has room.
     */
    public static function inTimeRoom(Money $amount, Money $concessions, Money $offer, Money $inTimePaid): Money
    {
        return self::netPrice($amount, $concessions, $offer)->minusAllowingNegative($inTimePaid)->max(Money::zero());
    }

    /**
     * Whether the charge's plan discount should be in force (R32), the four conditions and nothing else: it has an
     * offer; nothing ended the offer ($ended: a cancellation or a write-off in force); the in-time money is at least the
     * net price; and its allocations in force ($allocated) plus its adjustments in force other than the discount itself
     * ($otherAdjustments, concessions included) plus the offer are within its amount (late money on it blocks the
     * discount until that money is released).
     */
    public static function shouldBeInForce(Money $amount, Money $concessions, ?Money $offer, bool $ended, Money $inTimePaid, Money $allocated, Money $otherAdjustments): bool
    {
        return $offer !== null
            && ! $ended
            && $inTimePaid->compare(self::netPrice($amount, $concessions, $offer)) >= 0
            && $allocated->plus($otherAdjustments)->plus($offer)->compare($amount) <= 0;
    }
}
