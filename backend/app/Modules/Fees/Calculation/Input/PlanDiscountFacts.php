<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use App\Modules\Fees\Calculation\PlanDiscountRule;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A charge as its plan discount reads it (pilot plan F2.2), from Queries\Outstanding::planDiscountFacts() under the
 * caller's fee enrolment locks: its amount and offer; its concessions in force, its adjustments in force other than a
 * plan discount (concessions included), whether a plan discount is in force, and whether a cancellation or a write-off
 * is (the offer has ended, R31); its allocations in force, and of them those from payments received on or before the
 * offer's last day (in-time money: by the day the clerk typed, R48).
 */
final readonly class PlanDiscountFacts
{
    public string $chargeId;

    public string $studentId;

    public string $headId;

    public string $description;

    public Money $amount;

    public ?Money $offer;

    public ?CarbonImmutable $offerBy;

    public Money $concessions;

    public Money $otherAdjustments;

    public bool $discounted;

    public bool $ended;

    public Money $allocated;

    public Money $inTimePaid;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(string $chargeId, string $studentId, string $headId, string $description, Money $amount, ?Money $offer, ?CarbonImmutable $offerBy, Money $concessions, Money $otherAdjustments, bool $discounted, bool $ended, Money $allocated, Money $inTimePaid)
    {
        $this->chargeId = $chargeId;
        $this->studentId = $studentId;
        $this->headId = $headId;
        $this->description = $description;
        $this->amount = $amount;
        $this->offer = $offer;
        $this->offerBy = $offerBy;
        $this->concessions = $concessions;
        $this->otherAdjustments = $otherAdjustments;
        $this->discounted = $discounted;
        $this->ended = $ended;
        $this->allocated = $allocated;
        $this->inTimePaid = $inTimePaid;
    }

    /** Whether the offer is live: there is one, no plan discount is in force, and nothing ended it. */
    public function live(): bool
    {
        return $this->offer !== null && ! $this->discounted && ! $this->ended;
    }

    /** The net price (PlanDiscountRule::netPrice()): the amount less the concessions in force less the offer. */
    public function netPrice(): Money
    {
        return PlanDiscountRule::netPrice($this->amount, $this->concessions, $this->offer ?? Money::zero());
    }

    /**
     * What is still owed on the charge before any discount: its amount less its adjustments in force other than the
     * discount (`otherAdjustments`, which holds the concessions already) and its allocations in force.
     */
    public function owed(): Money
    {
        return $this->amount->minusAllowingNegative($this->otherAdjustments)->minusAllowingNegative($this->allocated);
    }

    /** How far what is on the charge plus the offer is past its amount (PlanDiscountRule::overAmount(); below nothing while it fits). */
    public function overAmount(): Money
    {
        return PlanDiscountRule::overAmount($this->amount, $this->allocated, $this->otherAdjustments, $this->offer ?? Money::zero());
    }

    /** Whether the discount should be in force now (PlanDiscountRule, the one statement of the rule). */
    public function shouldBeInForce(): bool
    {
        return PlanDiscountRule::shouldBeInForce($this->amount, $this->concessions, $this->offer, $this->ended, $this->inTimePaid, $this->allocated, $this->otherAdjustments);
    }
}
