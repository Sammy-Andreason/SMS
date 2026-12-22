<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\Calculation\Input\AssignedHead;
use App\Modules\Fees\Calculation\Input\EnrolmentFacts;
use App\Modules\Fees\Calculation\Input\ExistingCharge;
use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\Calculation\Input\FeeEnrolmentFacts;
use App\Modules\Fees\Calculation\Input\FeesStart;
use App\Modules\Fees\Calculation\Input\HeadFacts;
use App\Modules\Fees\Calculation\Input\InstalmentFacts;
use App\Modules\Fees\Calculation\Input\PlanFrom;
use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\PeriodKind;
use App\Modules\Fees\Support\DiscountRate;
use App\Modules\People\EnrolmentStatus;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Which charges one enrolment should have and does not, as of a day (design 3.7, 3.4): the heart of dues generation,
 * pure (no database, no clock, no container). GenerateDues (C5b) reads the inputs, runs this, and inserts and posts
 * what it returns; run again, it returns nothing, since it subtracts what exists. Every date is compared as a
 * calendar day (CalendarDay), whatever zone or time of day the caller's dates carry.
 *
 * - The billable months: none for a void enrolment or a fee enrolment marked not billed (R5); for a leaver, the
 *   billing period up to and including the month of leaving (D22); for an active or completed one, the whole
 *   billing period. Never a month before the fees start month (D53).
 * - The plan in force for a month: the plan row with the greatest `from` on or before it, or, for a month before
 *   every row, the earliest row (a month before billing_from is taken as billing_from, C4); rows after the billing
 *   period never meet a billable month.
 * - Plan heads: for each instalment due to be charged by $asOf (its issue day, but never before the enrolment's
 *   first billable month: rulings C5b R-a and I2), the billable months of its cover in force under its plan, for
 *   each plan head that applies in the month (every enrolment, or assigned for that month, D9), is priced in it
 *   (D8: a month with no price is not charged, so a price published mid-year charges the months from its start,
 *   on any plan) and is not already charged for it (D23: whatever the year, a month charged is never charged
 *   again). A part month is a full month (D21). Each run of consecutive months priced alike (the same price and the
 *   same plan rate in force: a run is split where either changes, phase C review I2, ruled on the owner's behalf)
 *   is one charge, priced at its price × months × (1 − the plan's rate), rounded once (InstalmentAmount, ruling M2);
 *   nothing after rounding, no charge. So an instalment a price change falls inside is two charges of it, and a
 *   half-yearly or annual payer pays what a monthly payer pays for the same months.
 * - A discount to earn (pilot plan F2.1, R29): where the plan's rate is above nothing and its term has pay-by days,
 *   the run is charged at the full price (no rate) and carries the discount as an offer (InstalmentAmount::discount,
 *   the rate, the days), unless nothing would be left to pay net of it (ExpectedCharge::offerStands, R43). A run
 *   also ends where the pay-by days in force change, so each charge has one offer.
 *   Where the school has a fixed last day (EnrolmentFacts::$offerLastDay), it governs every plan discount, whether
 *   the plan's term has days or none (review I3): nothing comes off when the charge is made, and the offer ends on
 *   that day. What decides the offer is whether the student is billed from on or before the day, not the day the
 *   charge happens to be made (review I2): a charge made after it still carries the offer, its last day already past
 *   (so only money received by the day earns it), and a student billed from a later month (a late joiner) pays the
 *   full price with no offer. The days in force then end no run.
 * - Once heads, with the first instalment: the instalment, of the plan in force in the first billable month, that
 *   covers it, once it is due to be charged. `once_per_year` once per enrolment, `once_on_admission` once per student and on
 *   the first enrolment only (D10); both only for a student who joined on or after the fees start month (design
 *   3.7: those already at the school paid them in the old books). Priced, and for a selected head assigned, in that
 *   first billable month: a once head priced or assigned only later is not charged that year. A once charge has no
 *   months (ExpectedCharge says why) and covers the billable period.
 * - The dates: ChargeDates (D53, ruling C5b R-c): issued on $asOf, the day it is made; due on the row's due day, or
 *   ten days (the setting) from $asOf when made after the row's issue day.
 *
 * - Concessions (C6, D11, D13): each new charge carries the adjustments of the approved concessions in force for its
 *   first month (ConcessionAmount), in the order given, together never more than the charge. A charge already issued
 *   is never in the result, so a concession never changes one (D13); none is applied unless given (D12: no sibling
 *   discount by itself).
 *
 * $existing holds every charge of the enrolment and every admission charge of the student (ExistingCharge); any
 * charge of a once head, whatever its source, stands for it. $heads leaves out archived heads; ad hoc heads in it
 * are never generated. The result follows the calendar's order, and the heads' within an instalment.
 */
final class ExpectedCharges
{
    /**
     * @param  list<PlanFrom>  $plans
     * @param  list<AssignedHead>  $assigned
     * @param  list<HeadFacts>  $heads
     * @param  list<InstalmentFacts>  $calendar
     * @param  list<ExistingCharge>  $existing
     * @param  list<FeeConcessionFacts>  $concessions  the approved ones, in the order they are applied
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
        RoundingMode $rounding,
        array $concessions = [],
    ): array {
        $billable = self::billableMonths($enrolment, $fees, $start);
        if ($billable === []) {
            return [];
        }
        $asOf = CalendarDay::of($asOf);
        $period = MonthRange::spanning($billable[0], $billable[count($billable) - 1]);
        $planOf = self::plansByMonth($plans, $billable);
        $existingOf = self::byHead($existing);
        $anchor = self::anchor($calendar, $period->first, $planOf[$period->first->toDateString()]);
        // The school's fixed last day, and whether this student may earn by it: billed from on or before it.
        $lastDay = $enrolment->offerLastDay;
        $billedByLastDay = $lastDay !== null && ! $period->first->greaterThan($lastDay);

        $charges = [];
        foreach ($calendar as $instalment) {
            // Expected from the row's issue day, but never before the enrolment's first billable month (ruling R-a):
            // a row billed ahead of the student's first month waits for it, and no charge is made ahead of its day.
            if (max($instalment->issueOn, $period->first)->greaterThan($asOf)) {
                continue;
            }
            $months = array_filter($billable, fn (CarbonImmutable $month): bool => self::within($instalment->coversFrom, $instalment->coversTo, $month)
                && $planOf[$month->toDateString()] === $instalment->plan);
            $dates = ChargeDates::for($instalment, $asOf, $start->lateIssueDueDays);

            foreach ($heads as $head) {
                if ($head->basis === FeeBasis::Plan) {
                    $charges = [...$charges, ...self::planCharges($head, $months, $enrolment->classId, $assigned, $existingOf[$head->id] ?? [], $prices, $instalment, $dates, $rounding, $lastDay, $billedByLastDay)];
                }
            }

            if ($instalment === $anchor && ! $enrolment->joinedOn->lessThan($start->startMonth)) {
                $charges = [...$charges, ...self::onceCharges($enrolment, $heads, $assigned, $prices, $existingOf, $period, $instalment, $dates)];
            }
        }

        // With none approved (most enrolments), the charges as made; otherwise each with the ones in force for it.
        return $concessions === [] ? $charges : array_map(fn (ExpectedCharge $charge): ExpectedCharge => $charge->withConcessions($concessions, $rounding), $charges);
    }

    /** @return list<CarbonImmutable> */
    private static function billableMonths(EnrolmentFacts $enrolment, FeeEnrolmentFacts $fees, FeesStart $start): array
    {
        $to = match ($enrolment->status) {
            EnrolmentStatus::Void => null,
            // An active enrolment has a leaving day only when one is recorded in advance: billed as a leaver from then.
            EnrolmentStatus::Left, EnrolmentStatus::Active => min($fees->billingTo, $enrolment->leftOn ?? $fees->billingTo),
            EnrolmentStatus::Completed => $fees->billingTo,
        };
        if ($to === null || $fees->kind === PeriodKind::NotBilled) {
            return [];
        }

        return MonthRange::monthsBetween(max($fees->billingFrom, $start->startMonth), $to);
    }

    /**
     * The plan in force in each billable month, keyed by the month's date: the row with the greatest `from` on or
     * before it, else the earliest row.
     *
     * @param  list<PlanFrom>  $plans
     * @param  list<CarbonImmutable>  $months
     * @return array<string, FeePlan|null>
     */
    private static function plansByMonth(array $plans, array $months): array
    {
        usort($plans, fn (PlanFrom $a, PlanFrom $b): int => $a->from <=> $b->from);
        $planOf = [];
        foreach ($months as $month) {
            $plan = $plans[0]->plan ?? null;
            foreach ($plans as $row) {
                if (! $row->from->greaterThan($month)) {
                    $plan = $row->plan;
                }
            }
            $planOf[$month->toDateString()] = $plan;
        }

        return $planOf;
    }

    /**
     * @param  list<ExistingCharge>  $existing
     * @return array<string, non-empty-list<ExistingCharge>>
     */
    private static function byHead(array $existing): array
    {
        $byHead = [];
        foreach ($existing as $charge) {
            $byHead[$charge->headId][] = $charge;
        }

        return $byHead;
    }

    /**
     * The instalment the once heads come with: of the plan in force in the first billable month, the one covering it.
     *
     * @param  list<InstalmentFacts>  $calendar
     */
    private static function anchor(array $calendar, CarbonImmutable $first, ?FeePlan $plan): ?InstalmentFacts
    {
        foreach ($calendar as $instalment) {
            if ($instalment->plan === $plan && self::within($instalment->coversFrom, $instalment->coversTo, $first)) {
                return $instalment;
            }
        }

        return null;
    }

    /**
     * One plan head's charges for $months of $instalment: the months it applies in, is priced in and has no charge
     * for, one charge per run.
     *
     * @param  array<int, CarbonImmutable>  $months
     * @param  list<AssignedHead>  $assigned
     * @param  list<ExistingCharge>  $existing  this head's
     * @return list<ExpectedCharge>
     */
    private static function planCharges(HeadFacts $head, array $months, string $classId, array $assigned, array $existing, PriceBook $prices, InstalmentFacts $instalment, ChargeDates $dates, RoundingMode $rounding, ?CarbonImmutable $offerLastDay, bool $billedByLastDay): array
    {
        $chargeable = [];
        $priced = [];
        // A run ends where the price or the plan's rate in force changes (phase C review I2, ruled: split), so each
        // charge is priced alike in all its months, as a monthly payer pays them; and where the pay-by days in force
        // change (pilot plan F2.1), so each charge carries one offer ('-' is none, never read as 0 days). With a fixed
        // last day the days are not read, so they end no run.
        $alike = [];
        foreach ($months as $month) {
            $price = $prices->unitPrice($head->id, $classId, $month);
            if ($price !== null && self::applies($head, $month, $assigned) && ! self::charged($month, $existing)) {
                $chargeable[] = $month;
                $priced[$month->toDateString()] = $price;
                $alike[$month->toDateString()] = InstalmentAmount::alike($price->amount, $prices->discountRate($instalment->plan, $month)).'|'.($offerLastDay !== null ? '-' : ($prices->payByDays($instalment->plan, $month) ?? '-'));
            }
        }

        $charges = [];
        foreach (MonthRange::runs($chargeable, $alike) as $run) {
            $price = $priced[$run->first->toDateString()];
            $rate = $prices->discountRate($instalment->plan, $run->first);
            $payBy = $prices->payByDays($instalment->plan, $run->first);
            $amount = InstalmentAmount::of($price->amount, $run->months, $rate, $rounding);
            // Nothing after rounding, no charge, the discount to earn or not (F2.1 review F2).
            if (! $amount->isPositive()) {
                continue;
            }
            $full = InstalmentAmount::of($price->amount, $run->months, '0', $rounding);
            // No discount; or, at a school with no fixed last day, one with no days: taken now, as the plan's rate.
            if (DiscountRate::isNone($rate) || ($offerLastDay === null && $payBy === null)) {
                $charges[] = self::charge($head, $run, $run->months, $instalment, $price, $amount, $dates);

                continue;
            }
            // The school's fixed last day stands in place of the days, and of a discount taken at once: a student billed
            // from after it pays the full price with no offer; any other has until that day, which is before the issue
            // day (days below nothing) on a charge made after it.
            if ($offerLastDay !== null) {
                if (! $billedByLastDay) {
                    $charges[] = self::charge($head, $run, $run->months, $instalment, $price, $full, $dates);

                    continue;
                }
                $payBy = (int) $dates->issuedOn->diffInDays($offerLastDay);
            }
            // Issued in full, the discount to earn by paying within $payBy days (R29). A discount that rounds to
            // nothing is no offer (ExpectedCharge::offerStands), so the charge is the full price, as without days.
            $charges[] = new ExpectedCharge($head->id, $head->basis, $run->first, $run->coversTo(), $run->months, $instalment->id, $price->lineId, $price->amount,
                $full, $dates->issuedOn, $dates->dueOn, [],
                InstalmentAmount::discount($price->amount, $run->months, $rate, $rounding), $rate, $payBy);
        }

        return $charges;
    }

    /**
     * @param  list<HeadFacts>  $heads
     * @param  list<AssignedHead>  $assigned
     * @param  array<string, non-empty-list<ExistingCharge>>  $existingOf
     * @return list<ExpectedCharge>
     */
    private static function onceCharges(EnrolmentFacts $enrolment, array $heads, array $assigned, PriceBook $prices, array $existingOf, MonthRange $period, InstalmentFacts $instalment, ChargeDates $dates): array
    {
        $charges = [];

        foreach ($heads as $head) {
            $once = $head->basis === FeeBasis::OncePerYear || ($head->basis === FeeBasis::OnceOnAdmission && $enrolment->isFirstEnrolment);
            if (! $once || ! self::applies($head, $period->first, $assigned) || isset($existingOf[$head->id])) {
                continue;
            }
            $price = $prices->unitPrice($head->id, $enrolment->classId, $period->first);
            if ($price !== null) {
                $charges[] = self::charge($head, $period, null, $instalment, $price, $price->amount, $dates);
            }
        }

        return $charges;
    }

    private static function charge(HeadFacts $head, MonthRange $covers, ?int $months, InstalmentFacts $instalment, PricedLine $price, Money $amount, ChargeDates $dates): ExpectedCharge
    {
        return new ExpectedCharge($head->id, $head->basis, $covers->first, $covers->coversTo(), $months, $instalment->id, $price->lineId, $price->amount, $amount, $dates->issuedOn, $dates->dueOn);
    }

    /** Whether $month falls from $from to $to, both included; a null $to is open-ended. */
    private static function within(CarbonImmutable $from, ?CarbonImmutable $to, CarbonImmutable $month): bool
    {
        return ! $from->greaterThan($month) && ($to === null || ! $to->lessThan($month));
    }

    /** @param  list<AssignedHead>  $assigned */
    private static function applies(HeadFacts $head, CarbonImmutable $month, array $assigned): bool
    {
        return $head->appliesTo === FeeAppliesTo::All
            || array_any($assigned, fn (AssignedHead $spell): bool => $spell->headId === $head->id && self::within($spell->from, $spell->to, $month));
    }

    /** @param  list<ExistingCharge>  $existing  one head's */
    private static function charged(CarbonImmutable $month, array $existing): bool
    {
        return array_any($existing, fn (ExistingCharge $charge): bool => $charge->coversFrom !== null && self::within($charge->coversFrom, $charge->coversTo, $month));
    }
}
