<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\FeeBasis;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One charge that should exist and does not (design 3.6, 3.7), as GenerateDues will insert it: the head and its
 * basis, the months it covers (the first of the first month to the last day of the last) and, for a plan head, how
 * many it charges, the instalment and the schedule line it was priced from, its unit amount (one month's price for
 * a plan head, the whole price for a once head) and its amount, and the days it is issued and due (calendar days).
 *
 * A once head's charge (once a year, on admission) has no months: it covers the billable period, which the
 * database's no-overlap rule uses to keep "once a year", but it is the head's whole price, charged in full (D21).
 * So a leaver's settlement (C11) and the Needs attention worklist read plan charges only, and never cancel part of
 * a once charge by month.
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

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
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
    }

    /** The translation key of the charge's description, by its basis (fees.charge.plan and the like). */
    public function descriptionKey(): string
    {
        return 'fees.charge.'.$this->basis->value;
    }
}
