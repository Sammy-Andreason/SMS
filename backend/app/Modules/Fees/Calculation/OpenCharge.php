<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A charge of a student with something still owed on it (design 3.8), as the Allocator orders it: its due day, its
 * fee head's position (Tuition first, D15), and what is outstanding (Queries\Outstanding: its amount less the
 * adjustments and allocations in force); and its description, which the payment form shows (the Allocator ignores
 * it).
 *
 * While a plan discount offer is live on it (pilot plan F2.2: it has an offer, no plan discount in force, no
 * cancellation or write-off in force; Queries\Outstanding::openCharges() fills these only then), it also carries the
 * offer ($discountOffer, by $discountBy), its amount and its concessions in force, and the money received in time
 * already on it ($inTimePaid). What a payment may place on it then depends on the day the money was received:
 * openFor().
 */
final readonly class OpenCharge
{
    public string $chargeId;

    public CarbonImmutable $dueOn;

    public int $headPosition;

    public Money $outstanding;

    public string $description;

    public ?Money $discountOffer;

    public ?CarbonImmutable $discountBy;

    public Money $inTimePaid;

    /** The charge's amount (its outstanding, when no offer is live: nothing reads it then). */
    public Money $amount;

    /** Its concessions in force (nothing, when no offer is live). */
    public Money $concessions;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(
        string $chargeId,
        CarbonImmutable $dueOn,
        int $headPosition,
        Money $outstanding,
        string $description,
        ?Money $discountOffer = null,
        ?CarbonImmutable $discountBy = null,
        ?Money $inTimePaid = null,
        ?Money $amount = null,
        ?Money $concessions = null,
    ) {
        $this->chargeId = $chargeId;
        $this->dueOn = $dueOn;
        $this->headPosition = $headPosition;
        $this->outstanding = $outstanding;
        $this->description = $description;
        $live = $discountOffer !== null && $discountBy !== null;
        $this->discountOffer = $live ? $discountOffer : null;
        $this->discountBy = $live ? CalendarDay::of($discountBy) : null;
        $this->inTimePaid = $inTimePaid ?? Money::zero();
        $this->amount = $amount ?? $outstanding;
        $this->concessions = $concessions ?? Money::zero();
    }

    /**
     * What money received on $receivedOn may place on the charge (R28): its outstanding; or, on a live offer, nothing
     * once the discount should be in force (PlanDiscountRule: the in-time money covers the net price and the offer
     * fits, so the discount fills the rest: within one pass of advance, the charge is closed, review I3), and for money
     * received on or before the last day no more than the net price less the in-time money already on it
     * (PlanDiscountRule::inTimeRoom()), while the discount can still be earned: not once late money stands on the
     * charge or what is on it has passed the net price (R172).
     */
    public function openFor(CarbonImmutable $receivedOn): Money
    {
        if ($this->discountOffer === null || $this->discountBy === null) {
            return $this->outstanding;
        }
        // Live, so no cancellation or write-off is in force, and the concessions are its only other adjustments.
        $allocated = $this->amount->minusAllowingNegative($this->concessions)->minusAllowingNegative($this->outstanding);
        if (PlanDiscountRule::shouldBeInForce($this->amount, $this->concessions, $this->discountOffer, false, $this->inTimePaid, $allocated, $this->concessions)) {
            return Money::zero();
        }
        // Late money; or the discount can no longer be earned (late money stands on the charge, or what is on it has
        // passed the net price since: a concession), so in-time money is placed as any other, nothing left held.
        if (CalendarDay::of($receivedOn)->greaterThan($this->discountBy) || $allocated->compare($this->inTimePaid) > 0
            || $allocated->compare(PlanDiscountRule::netPrice($this->amount, $this->concessions, $this->discountOffer)) > 0) {
            return $this->outstanding;
        }

        return $this->outstanding->min(PlanDiscountRule::inTimeRoom($this->amount, $this->concessions, $this->discountOffer, $this->inTimePaid));
    }

    /** This charge with $placed more on it from money received on $receivedOn (Allocator::applyAdvance, between lines). */
    public function withPlaced(Money $placed, CarbonImmutable $receivedOn): self
    {
        $inTime = $this->discountBy !== null && ! CalendarDay::of($receivedOn)->greaterThan($this->discountBy);

        return new self($this->chargeId, $this->dueOn, $this->headPosition, $this->outstanding->minus($placed), $this->description,
            $this->discountOffer, $this->discountBy, $inTime ? $this->inTimePaid->plus($placed) : $this->inTimePaid, $this->amount, $this->concessions);
    }
}
