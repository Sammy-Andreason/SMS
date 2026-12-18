<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Calculation\Allocator;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Calculation\Input\PlanDiscountFacts;
use App\Modules\Fees\Calculation\OpenCharge;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Support\DiscountRate;
use App\Modules\People\Models\Enrolment;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;

/**
 * The plan discounts a family can still earn (pilot plan F2.4; spec 6.1; ruling C-10), read only. An offer is live
 * here while its charge has an offer whose last day is today or later, no plan discount, cancellation or write-off
 * in force (PlanDiscountFacts::live()), and something still owed on it: the one statement of it for every screen
 * that shows such a charge owed.
 *
 * Two wordings, one each: the hint (hint(): "Pay Nu. X by D to get the N% discount.", the fees tab and the statement,
 * X what the family must hand over: forStudent()), and the offer beside a charge shown owed (text(): "Nu. 7,500.00
 * less if paid by 31 Mar 2026", the fees tab, the statement, the reminder by the app, the parent app, the defaulters
 * list and the ageing by class). Amounts and days in the house formats (Money::format, Column::DATE_FORMAT; R188).
 */
final class PlanDiscountOffers
{
    /**
     * $studentId's live offers whose last day is today or later, grouped by last day and rate, the earliest first.
     * `pay` is what the family must hand over today to earn the group's discounts: what money received today may
     * place on each of its charges (OpenCharge::openFor(): the net price less the in-time money on it), plus every
     * other open charge of the student the Allocator settles before the group's last (it pays by due day, then the
     * head's position, then the charge: older dues first). A group with nothing left to place is left out.
     *
     * @return list<array{pay: Money, by: CarbonImmutable, percent: string}>
     */
    public static function forStudent(string $studentId, CarbonImmutable $today): array
    {
        $today = CalendarDay::of($today);
        $open = Outstanding::openCharges([$studentId])[$studentId] ?? [];
        $open = Allocator::inOrder($open);
        $rates = FeeCharge::query()->whereKey(array_map(fn (OpenCharge $charge): string => $charge->chargeId, $open))->whereNotNull('plan_discount_rate')->get(['id', 'plan_discount_rate'])->keyBy('id');

        // Each group's last position in the Allocator's order, and what its own charges may still take.
        $groups = [];
        foreach ($open as $position => $charge) {
            if ($charge->discountBy === null || $charge->discountBy->lessThan($today)) {
                continue;
            }
            $percent = DiscountRate::toPercent($rates->get($charge->chargeId)->plan_discount_rate ?? '0');
            $key = $charge->discountBy->toDateString().'|'.$percent;
            $groups[$key] = [
                'by' => $charge->discountBy,
                'percent' => $percent,
                'last' => $position,
                'own' => ($groups[$key]['own'] ?? Money::zero())->plus($charge->openFor($today)),
            ];
        }

        $offers = [];
        foreach ($groups as $group) {
            if (! $group['own']->isPositive()) {
                continue;
            }
            $pay = Money::sum(array_map(fn (OpenCharge $charge): Money => $charge->openFor($today), array_slice($open, 0, $group['last'] + 1)));
            $offers[] = ['pay' => $pay, 'by' => $group['by'], 'percent' => $group['percent']];
        }
        usort($offers, fn (array $a, array $b): int => [$a['by']->toDateString(), $a['percent']] <=> [$b['by']->toDateString(), $b['percent']]);

        return $offers;
    }

    /**
     * The live offers on the charges of $studentIds (null: every student) still owed, by charge id, in the charges'
     * id order: whose student and enrolment, the enrolment's class (byClass()), the discount, and its last day.
     *
     * @param  list<string>|null  $studentIds
     * @return array<string, array{studentId: string, enrolmentId: string, classId: string, description: string, offer: Money, by: CarbonImmutable}>
     */
    public static function live(?array $studentIds, CarbonImmutable $today): array
    {
        if ($studentIds === []) {
            return [];
        }
        $charges = FeeCharge::query()->whereNotNull('plan_discount_amount')->where('plan_discount_by', '>=', CalendarDay::of($today)->toDateString())
            ->when($studentIds !== null, fn ($query) => $query->whereIn('student_id', $studentIds ?? []))
            ->select(['id', 'enrolment_id'])->addSelect(['class_id' => Enrolment::query()->select('class_id')->whereColumn('enrolments.id', 'fee_charges.enrolment_id')])
            ->orderBy('id')->get();
        if ($charges->isEmpty()) {
            return [];
        }
        $facts = Outstanding::planDiscountFacts(array_values($charges->map(fn (FeeCharge $charge): string => $charge->id)->all()));

        $live = [];
        foreach ($charges as $charge) {
            $fact = $facts[$charge->id] ?? null;
            if (! $fact instanceof PlanDiscountFacts || ! $fact->live() || $fact->offer === null || $fact->offerBy === null || ! $fact->owed()->isPositive()) {
                continue;
            }
            $live[$charge->id] = ['studentId' => $fact->studentId, 'enrolmentId' => $charge->enrolment_id, 'classId' => is_string($class = $charge->getAttribute('class_id')) ? $class : '', 'description' => $fact->description, 'offer' => $fact->offer, 'by' => $fact->offerBy];
        }

        return $live;
    }

    /**
     * The live offers of $studentIds as one line each: each last day's discounts summed (text()), joined by "; ".
     *
     * @param  list<string>  $studentIds
     * @return array<string, string> by student id; those with none left out
     */
    public static function byStudent(array $studentIds, CarbonImmutable $today): array
    {
        return self::lines(array_map(fn (array $offer): array => [$offer['studentId'], $offer['offer'], $offer['by']], array_values(self::live($studentIds, $today))));
    }

    /**
     * byStudent() from Outstanding::openCharges()'s answer already read (the payment form's, which re-renders on every
     * field), with no read of its own. The same offers as live(): openCharges() lists only the charges owed above
     * nothing (with no plan discount in force, its owed is PlanDiscountFacts::owed()) and gives a charge its offer only
     * while PlanDiscountFacts::live(); this keeps those whose last day is $today or later, compared as live() compares it.
     *
     * @param  array<string, list<OpenCharge>>  $open  by student id
     * @return array<string, string> by student id; those with none left out
     */
    public static function byStudentOf(array $open, CarbonImmutable $today): array
    {
        $day = CalendarDay::of($today)->toDateString();
        $offers = [];
        foreach ($open as $studentId => $charges) {
            foreach ($charges as $charge) {
                if ($charge->discountOffer !== null && $charge->discountBy !== null && $charge->discountBy->toDateString() >= $day) {
                    $offers[] = [(string) $studentId, $charge->discountOffer, $charge->discountBy];
                }
            }
        }

        return self::lines($offers);
    }

    /**
     * Every live offer of the school as one line per class (of the charge's enrolment), as byStudent() words it.
     *
     * @return array<string, string> by class id; classes with none left out
     */
    public static function byClass(CarbonImmutable $today): array
    {
        return self::lines(array_map(fn (array $offer): array => [$offer['classId'], $offer['offer'], $offer['by']], array_values(self::live(null, $today))));
    }

    /**
     * "That is with the plan discount, if paid in time: Nu. 7,500.00 less if paid by 31 Mar 2026", beside "Owed now" on
     * the deposit release form and the principal's row while $studentId has a live offer (ledger m62): owed now is then
     * the net price (OpenCharge::openFor()), where the fees tab shows the full price with the offer beside it. Null
     * with no live offer.
     *
     * @param  array<string, string>  $byStudent  byStudent()'s answer
     */
    public static function owedNowHint(array $byStudent, string $studentId): ?string
    {
        return isset($byStudent[$studentId]) ? (string) __('fees.deposit.owed_now_offer', ['offer' => $byStudent[$studentId]]) : null;
    }

    /** "Nu. 7,500.00 less if paid by 31 Mar 2026": the one wording of an offer beside a charge shown owed (C-10). */
    public static function text(Money $offer, CarbonImmutable $by): string
    {
        return (string) __('fees.discount.offer', ['amount' => $offer->format(), 'date' => self::day($by)]);
    }

    /**
     * text() of the live offer on $chargeId among $live (live()'s answer), or null when it has none.
     *
     * @param  array<string, array{offer: Money, by: CarbonImmutable}>  $live
     */
    public static function textFor(array $live, string $chargeId): ?string
    {
        return isset($live[$chargeId]) ? self::text($live[$chargeId]['offer'], $live[$chargeId]['by']) : null;
    }

    /**
     * "Pay Nu. 1,42,500.00 by 31 Mar 2026 to get the 5% discount." (`fees.discount.hint`): one of forStudent()'s.
     *
     * @param  array{pay: Money, by: CarbonImmutable, percent: string}  $offer
     */
    public static function hint(array $offer): string
    {
        return (string) __('fees.discount.hint', ['amount' => $offer['pay']->format(), 'date' => self::day($offer['by']), 'percent' => $offer['percent']]);
    }

    /** The day as the screens show one: 31 Mar 2026. */
    private static function day(CarbonImmutable $day): string
    {
        return $day->translatedFormat(Column::DATE_FORMAT);
    }

    /**
     * $offers grouped by their group, each group's offers summed by last day, earliest first, worded and joined.
     *
     * @param  list<array{string, Money, CarbonImmutable}>  $offers  each offer's group, amount and last day
     * @return array<string, string>
     */
    private static function lines(array $offers): array
    {
        $sums = [];
        foreach ($offers as [$group, $offer, $by]) {
            $day = $by->toDateString();
            $sums[$group][$day] = ($sums[$group][$day] ?? Money::zero())->plus($offer);
        }

        $lines = [];
        foreach ($sums as $group => $days) {
            ksort($days);
            $lines[$group] = implode('; ', array_map(fn (string $day, Money $offer): string => self::text($offer, CarbonImmutable::parse($day)), array_keys($days), $days));
        }

        return $lines;
    }
}
