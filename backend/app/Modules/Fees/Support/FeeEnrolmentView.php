<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentHead;
use App\Modules\Fees\PeriodKind;
use App\Modules\People\Models\Enrolment;
use Carbon\CarbonImmutable;

/**
 * One enrolment's fee side as the fee screens show it (Queries\FeeSetupRows, Queries\StudentFeeSummary): its fee
 * enrolment's billing period, plans and heads, or, while it has none, the defaults EnsureFeeEnrolment would make
 * (none at all before the year has a fee calendar). Nothing is made to show it.
 */
final readonly class FeeEnrolmentView
{
    /**
     * @param  list<array{from: CarbonImmutable, plan: FeePlan}>  $plans  in month order
     * @param  list<array{id: string, head: string, from: CarbonImmutable, to: ?CarbonImmutable}>  $heads  in month order
     */
    private function __construct(
        public ?string $feeEnrolmentId,
        public ?CarbonImmutable $billingFrom,
        public ?CarbonImmutable $billingTo,
        public ?PeriodKind $kind,
        public array $plans,
        public array $heads,
        public bool $onDefaults,
    ) {}

    public static function of(FeeEnrolment $fe): self
    {
        $plans = $fe->plans->sortBy(fn ($row): string => $row->effective_from->toDateString())->values()
            ->map(fn ($row): array => ['from' => $row->effective_from, 'plan' => $row->plan])->all();
        $heads = $fe->heads->sortBy(fn (FeeEnrolmentHead $row): string => $row->from_month->toDateString().$row->head->name)->values()
            ->map(fn (FeeEnrolmentHead $row): array => ['id' => $row->id, 'head' => $row->head->name, 'from' => $row->from_month, 'to' => $row->to_month])->all();

        return new self($fe->id, $fe->billing_from, $fe->billing_to, $fe->period_kind, array_values($plans), array_values($heads), $fe->confirmed_by_user_id === null);
    }

    /**
     * The defaults for an enrolment with no fee enrolment yet: from its year's fee months when the calendar is made
     * and fees are started, else no period at all; the default plan either way.
     *
     * @param  list<CarbonImmutable>  $feeMonths
     */
    public static function defaults(Enrolment $enrolment, array $feeMonths, ?CarbonImmutable $startMonth, FeePlan $defaultPlan): self
    {
        if ($feeMonths === [] || $startMonth === null) {
            return new self(null, null, null, null, [], [], true);
        }
        $period = FeeEnrolmentMonths::of($enrolment, $feeMonths, $startMonth)->defaultPeriod();

        return new self(null, $period['from'], $period['to'], $period['kind'], [['from' => $period['from'], 'plan' => $defaultPlan]], [], true);
    }

    /**
     * The plan in force in $month, or, outside the billing period, at its nearer end (the plan a student starts or
     * ends the year on); the default plan before any fee enrolment exists.
     */
    public function planAt(CarbonImmutable $month): ?FeePlan
    {
        $month = $this->withinPeriod($month);
        $plan = null;
        foreach ($this->plans as $row) {
            if (! $row['from']->greaterThan($month)) {
                $plan = $row['plan'];
            }
        }

        return $plan ?? ($this->plans[0]['plan'] ?? null);
    }

    /**
     * The next plan change after $month (kept within the billing period, as planAt()), if one is set.
     *
     * @return array{from: CarbonImmutable, plan: FeePlan}|null
     */
    public function nextPlanAfter(CarbonImmutable $month): ?array
    {
        $month = $this->withinPeriod($month);
        foreach ($this->plans as $row) {
            if ($row['from']->greaterThan($month)) {
                return $row;
            }
        }

        return null;
    }

    private function withinPeriod(CarbonImmutable $month): CarbonImmutable
    {
        $month = $month->startOfMonth();

        return $this->billingFrom === null || $this->billingTo === null ? $month : min(max($month, $this->billingFrom), $this->billingTo->startOfMonth());
    }

    /** @return list<array{id: string, head: string, from: CarbonImmutable, to: ?CarbonImmutable}> the heads not ended before $month */
    public function headsFrom(CarbonImmutable $month): array
    {
        return array_values(array_filter($this->heads, fn (array $row): bool => $row['to'] === null || ! $row['to']->lessThan($month->startOfMonth())));
    }
}
