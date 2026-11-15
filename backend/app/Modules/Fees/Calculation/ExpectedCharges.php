<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\Calculation\Input\AssignedHead;
use App\Modules\Fees\Calculation\Input\EnrolmentFacts;
use App\Modules\Fees\Calculation\Input\ExistingCharge;
use App\Modules\Fees\Calculation\Input\FeeEnrolmentFacts;
use App\Modules\Fees\Calculation\Input\FeesStart;
use App\Modules\Fees\Calculation\Input\HeadFacts;
use App\Modules\Fees\Calculation\Input\InstalmentFacts;
use App\Modules\Fees\Calculation\Input\PlanFrom;
use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\PeriodKind;
use App\Modules\People\EnrolmentStatus;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Which charges one enrolment should have and does not, as of a day (design 3.7, 3.4): the heart of dues generation,
 * pure (no database, no clock, no container). GenerateDues (C5b) reads the inputs, runs this, and inserts and posts
 * what it returns; run again, it returns nothing, since it subtracts what exists.
 *
 * - The billable months: none for a void enrolment or a fee enrolment marked not billed (R5); for a leaver, the
 *   billing period up to and including the month of leaving (D22); for an active or completed one, the whole
 *   billing period. Never a month before the fees start month (D53).
 * - The plan in force for a month: the plan row with the greatest `from` on or before it, or, for a month before
 *   every row, the earliest row (a month before billing_from is taken as billing_from, C4); rows after the billing
 *   period never meet a billable month.
 * - Plan heads: for each instalment issued by $asOf, the billable months of its cover in force under its plan, for
 *   each plan head that applies in the month (every enrolment, or assigned for that month, D9) and is not already
 *   charged for it (D23: whatever the year, a month charged is never charged again). A part month is a full month
 *   (D21). Each run of consecutive months is one charge, priced at the first month's price × months × (1 − the
 *   plan's rate), rounded once (InstalmentAmount, ruling M2). No price, or nothing after rounding, no charge (D8).
 * - Once heads, with the first instalment charged: the instalment, of the plan in force then, that covers the first
 *   billable month, once it is issued. `once_per_year` once per enrolment, `once_on_admission` once per student and
 *   on the first enrolment only (D10); both only for a student who joined on or after the fees start month (design
 *   3.7: those already at the school paid them in the old books). A once charge covers the billable months, so the
 *   database's no-overlap rule backs "once a year" up, and its amount is the head's whole price.
 * - The dates (D53): issued on the instalment's issue day when that day is open (on or after $earliestOpenDate;
 *   with none open, today), else today. Due on the instalment's due day; when made after its issue day, on the
 *   later of that and today plus the late-issue days, so a charge is never overdue on the day it is made.
 *
 * $existing holds every charge of the enrolment and every admission charge of the student (ExistingCharge).
 * $heads leaves out archived heads; ad hoc heads in it are never generated. The result follows the calendar's order,
 * and the heads' within an instalment.
 */
final class ExpectedCharges
{
    /**
     * @param  list<PlanFrom>  $plans
     * @param  list<AssignedHead>  $assigned
     * @param  list<HeadFacts>  $heads
     * @param  list<InstalmentFacts>  $calendar
     * @param  list<ExistingCharge>  $existing
     * @return list<ExpectedCharge>
     */
    public static function for(
        EnrolmentFacts $enrolment,
        FeeEnrolmentFacts $fees,
        array $plans,
        array $assigned,
        array $heads,
        PriceBook $prices,
        array $calendar,
        array $existing,
        FeesStart $start,
        CarbonImmutable $asOf,
        ?CarbonImmutable $earliestOpenDate,
        RoundingMode $rounding,
    ): array {
        $billable = self::billableMonths($enrolment, $fees, $start);
        if ($billable === []) {
            return [];
        }
        usort($plans, fn (PlanFrom $a, PlanFrom $b): int => $a->from <=> $b->from);
        $anchor = self::anchor($calendar, $billable[0], self::planAt($plans, $billable[0]));

        $charges = [];
        foreach ($calendar as $instalment) {
            if ($instalment->issueOn->greaterThan($asOf)) {
                continue;
            }
            $months = array_filter($billable, fn (CarbonImmutable $month): bool => self::covers($instalment, $month) && self::planAt($plans, $month) === $instalment->plan);
            $dates = self::dates($instalment, $asOf, $earliestOpenDate, $start);

            foreach ($heads as $head) {
                if ($head->basis !== FeeBasis::Plan) {
                    continue;
                }
                $uncharged = array_filter($months, fn (CarbonImmutable $month): bool => self::applies($head, $month, $assigned) && ! self::charged($head->id, $month, $existing));

                foreach (MonthRange::runs($uncharged) as $run) {
                    $priced = $prices->unitPrice($head->id, $enrolment->classId, $run->first);
                    if ($priced === null) {
                        continue;
                    }
                    $amount = InstalmentAmount::of($priced->amount, $run->months, $prices->discountRate($instalment->plan, $run->first), $rounding);
                    if ($amount->isPositive()) {
                        $charges[] = new ExpectedCharge($head->id, $head->basis, $run->first, $run->coversTo(), $run->months, $instalment->id, $priced->lineId, $priced->amount, $amount, $dates[0], $dates[1], self::descriptionKey($head));
                    }
                }
            }

            if ($instalment === $anchor && ! $enrolment->joinedOn->lessThan($start->startMonth)) {
                $charges = [...$charges, ...self::onceCharges($enrolment, $heads, $assigned, $prices, $existing, $billable, $instalment, $dates)];
            }
        }

        return $charges;
    }

    /**
     * The plan in force in $month: the row with the greatest `from` on or before it, else the earliest row.
     *
     * @param  list<PlanFrom>  $plans  in month order
     */
    private static function planAt(array $plans, CarbonImmutable $month): ?FeePlan
    {
        $plan = $plans[0]->plan ?? null;
        foreach ($plans as $row) {
            if (! $row->from->greaterThan($month)) {
                $plan = $row->plan;
            }
        }

        return $plan;
    }

    /**
     * @return list<CarbonImmutable>
     */
    private static function billableMonths(EnrolmentFacts $enrolment, FeeEnrolmentFacts $fees, FeesStart $start): array
    {
        if ($enrolment->status === EnrolmentStatus::Void->value || $fees->kind === PeriodKind::NotBilled) {
            return [];
        }
        $to = $fees->billingTo;
        if ($enrolment->status === EnrolmentStatus::Left->value && $enrolment->leftOn !== null) {
            $to = min($to, $enrolment->leftOn);
        }

        return MonthRange::monthsBetween(max($fees->billingFrom, $start->startMonth), $to);
    }

    /**
     * The instalment the once heads come with: of the plan in force in the first billable month, the one covering it.
     *
     * @param  list<InstalmentFacts>  $calendar
     */
    private static function anchor(array $calendar, CarbonImmutable $first, ?FeePlan $plan): ?InstalmentFacts
    {
        foreach ($calendar as $instalment) {
            if ($instalment->plan === $plan && self::covers($instalment, $first)) {
                return $instalment;
            }
        }

        return null;
    }

    /**
     * @param  list<HeadFacts>  $heads
     * @param  list<AssignedHead>  $assigned
     * @param  list<ExistingCharge>  $existing
     * @param  non-empty-list<CarbonImmutable>  $billable
     * @param  array{CarbonImmutable, CarbonImmutable}  $dates
     * @return list<ExpectedCharge>
     */
    private static function onceCharges(EnrolmentFacts $enrolment, array $heads, array $assigned, PriceBook $prices, array $existing, array $billable, InstalmentFacts $instalment, array $dates): array
    {
        $first = $billable[0];
        $period = MonthRange::runs($billable)[0];
        $charges = [];

        foreach ($heads as $head) {
            $once = $head->basis === FeeBasis::OncePerYear || ($head->basis === FeeBasis::OnceOnAdmission && $enrolment->isFirstEnrolment);
            if (! $once || ! self::applies($head, $first, $assigned) || self::hasCharge($head->id, $existing)) {
                continue;
            }
            $priced = $prices->unitPrice($head->id, $enrolment->classId, $first);
            if ($priced !== null) {
                $charges[] = new ExpectedCharge($head->id, $head->basis, $period->first, $period->coversTo(), $period->months, $instalment->id, $priced->lineId, $priced->amount, $priced->amount, $dates[0], $dates[1], self::descriptionKey($head));
            }
        }

        return $charges;
    }

    private static function covers(InstalmentFacts $instalment, CarbonImmutable $month): bool
    {
        return ! $instalment->coversFrom->greaterThan($month) && ! $instalment->coversTo->lessThan($month);
    }

    /** @param  list<AssignedHead>  $assigned */
    private static function applies(HeadFacts $head, CarbonImmutable $month, array $assigned): bool
    {
        if ($head->appliesTo === FeeAppliesTo::All) {
            return true;
        }
        foreach ($assigned as $spell) {
            if ($spell->headId === $head->id && ! $spell->from->greaterThan($month) && ($spell->to === null || ! $spell->to->lessThan($month))) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<ExistingCharge>  $existing */
    private static function charged(string $headId, CarbonImmutable $month, array $existing): bool
    {
        foreach ($existing as $charge) {
            if ($charge->headId === $headId && $charge->coversFrom !== null && $charge->coversTo !== null
                && ! $charge->coversFrom->greaterThan($month) && ! $charge->coversTo->lessThan($month)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<ExistingCharge>  $existing */
    private static function hasCharge(string $headId, array $existing): bool
    {
        foreach ($existing as $charge) {
            if ($charge->headId === $headId) {
                return true;
            }
        }

        return false;
    }

    /**
     * [issued on, due on] for a charge of $instalment made on $asOf (D53).
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private static function dates(InstalmentFacts $instalment, CarbonImmutable $asOf, ?CarbonImmutable $earliestOpenDate, FeesStart $start): array
    {
        $open = $earliestOpenDate !== null && ! $instalment->issueOn->lessThan($earliestOpenDate);
        $issuedOn = $open ? $instalment->issueOn : $asOf;
        $dueOn = $asOf->greaterThan($instalment->issueOn) ? max($instalment->dueOn, $asOf->addDays($start->lateIssueDueDays)) : $instalment->dueOn;

        return [$issuedOn, $dueOn];
    }

    private static function descriptionKey(HeadFacts $head): string
    {
        return 'fees.charge.'.$head->basis->value;
    }
}
