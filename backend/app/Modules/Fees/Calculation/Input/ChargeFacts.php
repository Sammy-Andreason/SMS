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
 * it covers and counts (none for a charge with no months), the day it was issued; what reduces it now: its
 * adjustments in force and its allocations in force (the allocations in the order a cancellation releases them, the
 * caller's: newest first); the concessions its concession adjustments applied, by id, as generation reads them; and
 * the school's rounding (`fees.rounding`), which a concession written again for the months kept is rounded by.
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

    /** @var list<InForceAdjustment> */
    public array $adjustments;

    /** @var list<InForceAllocation> */
    public array $allocations;

    /** @var array<string, FeeConcessionFacts> */
    public array $concessions;

    public RoundingMode $rounding;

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
        array $adjustments,
        array $allocations,
        array $concessions,
        RoundingMode $rounding,
    ) {
        $this->headId = $headId;
        $this->basis = $basis;
        $this->amount = $amount;
        $this->months = $months;
        $this->coversFrom = CalendarDay::orNull($coversFrom);
        $this->coversTo = CalendarDay::orNull($coversTo);
        $this->issuedOn = CalendarDay::of($issuedOn);
        $this->adjustments = $adjustments;
        $this->allocations = $allocations;
        $this->concessions = $concessions;
        $this->rounding = $rounding;
    }
}
