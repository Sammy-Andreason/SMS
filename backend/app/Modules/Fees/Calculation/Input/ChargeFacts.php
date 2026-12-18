<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\FeeBasis;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * A charge as it is now, for a cancellation plan (design 3.6, 4.4): its head and basis, its gross amount, the months
 * it covers and counts (none for a charge with no months), the day it was issued and the day it is due (C12: its status
 * words, ChargeStatus); what reduces it now: its
 * adjustments in force and its allocations in force (the allocations in the order a cancellation releases them, the
 * caller's: newest first); the concessions its concession adjustments applied, by id, as generation reads them;
 * the school's rounding (`fees.rounding`), which a concession written again for the months kept is rounded by; and the
 * money paid on it and released to advance that the student still holds ($releasedHeld: released, of payments that
 * stand, no more than the advance the books hold for the student now; fees F1), which LeaverSettlement::away() counts
 * as paid, so months away are never cancelled into credit.
 */
final readonly class ChargeFacts
{
    public string $headId;

    public FeeBasis $basis;

    public Money $amount;

    public ?int $months;

    public ?CarbonImmutable $coversFrom;

    public ?CarbonImmutable $coversTo;

    public CarbonImmutable $issuedOn;

    public CarbonImmutable $dueOn;

    /** @var list<InForceAdjustment> */
    public array $adjustments;

    /** @var list<InForceAllocation> */
    public array $allocations;

    /** @var array<string, FeeConcessionFacts> */
    public array $concessions;

    public RoundingMode $rounding;

    public Money $releasedHeld;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why). Dates are kept as
    // calendar days (CalendarDay), so the calculation compares days, never instants.
    /**
     * @param  list<InForceAdjustment>  $adjustments
     * @param  list<InForceAllocation>  $allocations
     * @param  array<string, FeeConcessionFacts>  $concessions
     */
    public function __construct(
        string $headId,
        FeeBasis $basis,
        Money $amount,
        ?int $months,
        ?CarbonImmutable $coversFrom,
        ?CarbonImmutable $coversTo,
        CarbonImmutable $issuedOn,
        CarbonImmutable $dueOn,
        array $adjustments,
        array $allocations,
        array $concessions,
        RoundingMode $rounding,
        ?Money $releasedHeld = null,
    ) {
        $this->headId = $headId;
        $this->basis = $basis;
        $this->amount = $amount;
        $this->months = $months;
        $this->coversFrom = CalendarDay::orNull($coversFrom);
        $this->coversTo = CalendarDay::orNull($coversTo);
        $this->issuedOn = CalendarDay::of($issuedOn);
        $this->dueOn = CalendarDay::of($dueOn);
        $this->adjustments = $adjustments;
        $this->allocations = $allocations;
        $this->concessions = $concessions;
        $this->rounding = $rounding;
        $this->releasedHeld = $releasedHeld ?? Money::zero();
    }

    /** What is paid on it: its allocations in force, summed (simplify C12 #2: the one sum ChargeStatus and LeaverSettlement read). */
    public function paid(): Money
    {
        return Money::sum(array_map(fn (InForceAllocation $allocation): Money => $allocation->amount, $this->allocations));
    }
}
