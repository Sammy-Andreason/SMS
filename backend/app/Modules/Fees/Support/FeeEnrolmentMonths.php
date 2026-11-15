<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\PeriodKind;
use App\Modules\People\Models\Enrolment;
use Carbon\CarbonImmutable;

/**
 * The months an enrolment may be billed (design 3.5, D53): the year's fee months (Queries\FeeMonths, from its fee
 * calendar), none before the month the student joined and none before the fees start month. EnsureFeeEnrolment
 * makes the default billing period from them, SetBillingPeriod keeps a chosen one within them, and the fee setup
 * screen shows the default for an enrolment with no fee enrolment yet.
 */
final readonly class FeeEnrolmentMonths
{
    /**
     * @param  list<CarbonImmutable>  $feeMonths  the year's fee months (firsts of months, in order); never empty
     */
    private function __construct(public CarbonImmutable $earliest, public CarbonImmutable $last, private array $feeMonths) {}

    /**
     * @param  list<CarbonImmutable>  $feeMonths  the year's fee months, in order; the caller refuses an empty list
     */
    public static function of(Enrolment $enrolment, array $feeMonths, CarbonImmutable $startMonth): self
    {
        $first = $feeMonths[0];
        $last = $feeMonths[count($feeMonths) - 1];
        $joined = CarbonImmutable::parse($enrolment->joined_on->toDateString())->startOfMonth();

        return new self(max($first, $joined, $startMonth->startOfMonth()), $last, $feeMonths);
    }

    /**
     * The default billing period: from the earliest month to the year's last fee month, full year (D7). When no fee
     * month is left (the student joined, or fees start, after the year's last fee month), the year's last month
     * marked not billed: the fee enrolment exists, for locking and opening arrears (R5), and nothing is charged.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable, kind: PeriodKind}
     */
    public function defaultPeriod(): array
    {
        return $this->earliest->greaterThan($this->last)
            ? ['from' => $this->last, 'to' => $this->last->endOfMonth(), 'kind' => PeriodKind::NotBilled]
            : ['from' => $this->earliest, 'to' => $this->last->endOfMonth(), 'kind' => PeriodKind::FullYear];
    }

    /**
     * The months a billing period may hold, from the earliest to the year's last fee month (none when no fee month
     * is left).
     *
     * @return list<CarbonImmutable>
     */
    public function billable(): array
    {
        return array_values(array_filter($this->feeMonths, fn (CarbonImmutable $month): bool => ! $month->lessThan($this->earliest)));
    }
}
