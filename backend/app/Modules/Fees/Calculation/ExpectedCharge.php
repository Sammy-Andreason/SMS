<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\FeeBasis;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * One charge that should exist and does not (design 3.6, 3.7), as GenerateDues will insert it: the head and its
 * basis, the months it covers (the first of the first month to the last day of the last) and, for a plan head, how
 * many it charges, the instalment and the schedule line it was priced from, its unit amount (one month's price for
 * a plan head, the whole price for a once head) and its amount, the days it is issued and due (calendar days), and
 * the concession adjustments written with it (C6: the charge keeps its gross amount, design 3.6).
 *
 * A once head's charge (once a year, on admission) has no months: it covers the billable period, which the
 * database's no-overlap rule uses to keep "once a year", but it is the head's whole price, charged in full (D21).
 * So a leaver's settlement (C11) and the Needs attention worklist read plan charges only, and never cancel part of
 * a once charge by month.
 *
 * A plan charge whose plan term has pay-by days (pilot plan F2.1, R29) is the full price and carries the offer it is
 * issued with: the discount (`planDiscount`, InstalmentAmount::discount), its rate and the days, from its issue day,
 * to pay within. The offer is whole or absent, never cut down (R43): there is none when the charge less the
 * concessions written with it is at or below it (a 95% to 100% scholarship), since in-time money would then find no
 * net price to pay. offerStands() is that rule, applied when the charge is made and again with its concessions.
 */
final readonly class ExpectedCharge
{
    public string $headId;

    public FeeBasis $basis;

    public CarbonImmutable $coversFrom;

    public CarbonImmutable $coversTo;

    public ?int $months;

    public ?string $instalmentId;

    public ?string $scheduleLineId;

    public Money $unitAmount;

    public Money $amount;

    public CarbonImmutable $issuedOn;

    public CarbonImmutable $dueOn;

    /** @var list<ExpectedConcession> the concession adjustments written with it (C6), in the order given */
    public array $concessions;

    /** The offer's discount (pilot plan F2.1), or null: none to earn. */
    public ?Money $planDiscount;

    /** The offer's rate, as numeric(9,6) gives it, or null. */
    public ?string $planDiscountRate;

    /** The offer's days to pay within, from the issue day, or null. Below nothing: its last day is before the issue day (a school's fixed last day, on a charge made after it). */
    public ?int $payByDays;

    /**
     * What the charge would be with its plan discount taken at issue: its amount less the discount it was offered,
     * even one R43 left off for its concessions; its amount when none was offered (F2.1 review F1: a class correction
     * prices afresh on the stored charge's footing).
     */
    public Money $atIssueAmount;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    /** @param  list<ExpectedConcession>  $concessions */
    public function __construct(
        string $headId,
        FeeBasis $basis,
        CarbonImmutable $coversFrom,
        CarbonImmutable $coversTo,
        ?int $months,
        ?string $instalmentId,
        ?string $scheduleLineId,
        Money $unitAmount,
        Money $amount,
        CarbonImmutable $issuedOn,
        CarbonImmutable $dueOn,
        array $concessions = [],
        ?Money $planDiscount = null,
        ?string $planDiscountRate = null,
        ?int $payByDays = null,
    ) {
        $this->headId = $headId;
        $this->basis = $basis;
        $this->coversFrom = $coversFrom;
        $this->coversTo = $coversTo;
        $this->months = $months;
        $this->instalmentId = $instalmentId;
        $this->scheduleLineId = $scheduleLineId;
        $this->unitAmount = $unitAmount;
        $this->amount = $amount;
        $this->issuedOn = $issuedOn;
        $this->dueOn = $dueOn;
        $this->concessions = $concessions;
        $stands = $planDiscount !== null && $planDiscountRate !== null && $payByDays !== null
            && self::offerStands($amount, $concessions, $planDiscount);
        $this->planDiscount = $stands ? $planDiscount : null;
        $this->planDiscountRate = $stands ? $planDiscountRate : null;
        $this->payByDays = $stands ? $payByDays : null;
        $this->atIssueAmount = $planDiscount === null ? $amount : $amount->minusAllowingNegative($planDiscount);
    }

    /**
     * Whether an offer of $discount stands on a charge of $amount with $concessions written with it (R43): a discount
     * above nothing, below what the concessions leave of the charge.
     *
     * @param  list<ExpectedConcession>  $concessions
     */
    public static function offerStands(Money $amount, array $concessions, Money $discount): bool
    {
        $left = $amount->minusAllowingNegative(self::totalOf($concessions));

        return $discount->isPositive() && $left->compare($discount) > 0;
    }

    /** What the concessions written with the charge take off it, together. */
    public function concessionTotal(): Money
    {
        return self::totalOf($this->concessions);
    }

    /** @param  list<ExpectedConcession>  $concessions */
    private static function totalOf(array $concessions): Money
    {
        return Money::sum(array_map(fn (ExpectedConcession $written): Money => $written->amount, $concessions));
    }

    /** The last day to pay by to earn the offer: the issue day plus the days (R29); null with no offer. */
    public function planDiscountBy(): ?CarbonImmutable
    {
        return $this->payByDays === null ? null : $this->issuedOn->addDays($this->payByDays);
    }

    /**
     * This charge with the concessions in force for its first month (ConcessionAmount), each capped at what those
     * before it left of the charge; one with nothing left to take is not written. Its offer is kept only while it still stands with them (R43).
     *
     * @param  list<FeeConcessionFacts>  $concessions
     * @param  array<string, list<string>>  $given  by concession id, the months (firsts, Y-m-d) another charge already
     *                                              carries it for: a fixed concession counts none of them
     */
    public function withConcessions(array $concessions, RoundingMode $mode, array $given = []): self
    {
        $left = $this->amount;
        $written = [];
        foreach ($concessions as $concession) {
            $amount = ConcessionAmount::for($concession, $this, $mode, $given[$concession->id] ?? [])?->min($left);
            if ($amount !== null && $amount->isPositive()) {
                $written[] = new ExpectedConcession($concession->id, $amount);
                $left = $left->minus($amount);
            }
        }

        return new self($this->headId, $this->basis, $this->coversFrom, $this->coversTo, $this->months, $this->instalmentId, $this->scheduleLineId, $this->unitAmount, $this->amount, $this->issuedOn, $this->dueOn, $written,
            $this->planDiscount, $this->planDiscountRate, $this->payByDays);
    }

    /** The translation key of the charge's description, by its basis (fees.charge.plan and the like). */
    public function descriptionKey(): string
    {
        return 'fees.charge.'.$this->basis->value;
    }
}
