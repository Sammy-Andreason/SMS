<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Calculation\LeaverCancellation;
use App\Modules\Fees\Calculation\LeaverSettlement;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * A leaver's charges and a returning student's months (design 4.3, O13, O14), the one statement of each for the
 * Actions (SettleLeaver, ReissueCancelledMonths) and the Needs attention worklist (simplify C11 #6, #7):
 *
 * - toSettle(): what a settlement reads of an enrolment that left: its plan charges and its ad hoc charges with a
 *   cover (C9 M5), from the schedule or by hand (never a module's charge nor the opening balance; never a once charge,
 *   D21), covering a month after the month it left, with no request waiting (that one waits for the principal);
 * - plan(): the settlement as read now, for the worklist (SettleLeaver works it out again under its locks);
 * - reissuable(): the settlement's cancellations in force (`leaving_from` set, review I3) on an enrolment's charges
 *   that reach the month of return or later (to `leaving_to`, or to the charge's last month): what a re-issue reverses;
 *   a re-issue's own cancellation of the months away ends before the return, so it is never offered again;
 * - returnMonth(): the month a student came back (review I1): the first month of the first placement after the last
 *   gap between one placement's end and the next one's start (a section change is contiguous: the next placement
 *   starts the day after the last ends). A return the day after leaving leaves no gap: then the current placement's
 *   first month. Only asked of an enrolment with a settlement's mark in force, which only a leaver's settlement
 *   writes, so it is a return either way (ruling C11-R5, replaced).
 */
final class LeaverCharges
{
    /** @return Builder<FeeCharge> */
    public static function toSettle(Enrolment $enrolment): Builder
    {
        $after = CarbonImmutable::parse((string) $enrolment->left_on?->toDateString())->startOfMonth()->addMonth();

        return FeeCharge::query()->where('enrolment_id', $enrolment->id)
            ->whereIn('basis', [FeeBasis::Plan, FeeBasis::AdHoc])
            ->whereIn('source', [ChargeSource::Schedule, ChargeSource::AdHoc])
            ->where('covers_to', '>=', $after->toDateString())
            ->whereNotExists(fn (QueryBuilder $request) => $request->selectRaw('1')->from('fee_adjustment_requests')
                ->whereColumn('fee_adjustment_requests.fee_charge_id', 'fee_charges.id')
                ->where('fee_adjustment_requests.status', AdjustmentRequestStatus::Submitted->value))
            ->orderBy('covers_from')->orderBy('id');
    }

    /** @return list<LeaverCancellation> */
    public static function plan(Enrolment $enrolment): array
    {
        if ($enrolment->left_on === null) {
            return [];
        }
        $facts = [];
        foreach (self::toSettle($enrolment)->get() as $charge) {
            $facts[$charge->id] = ChargeState::facts($charge);
        }

        return LeaverSettlement::for(CarbonImmutable::parse($enrolment->left_on->toDateString()), $facts);
    }

    /**
     * The latest day the student left, as the settlement's marks in force on $enrolmentId's charges keep it (null when
     * none keeps it).
     */
    public static function leftOn(string $enrolmentId): ?CarbonImmutable
    {
        $day = self::marks()->join('fee_charges', 'fee_charges.id', '=', 'fee_charge_adjustments.fee_charge_id')
            ->where('fee_charges.enrolment_id', $enrolmentId)->max('fee_charge_adjustments.left_on');

        return is_string($day) ? CarbonImmutable::parse(substr($day, 0, 10)) : null;
    }

    /** @return Builder<FeeChargeAdjustment> */
    public static function reissuable(string $enrolmentId, CarbonImmutable $back): Builder
    {
        return self::marks()->join('fee_charges', 'fee_charges.id', '=', 'fee_charge_adjustments.fee_charge_id')
            ->where('fee_charges.enrolment_id', $enrolmentId)
            ->whereRaw('coalesce(fee_charge_adjustments.leaving_to, fee_charges.covers_to) >= ?', [$back->toDateString()])
            ->select('fee_charge_adjustments.*');
    }

    /**
     * The settlement's cancellations in force (`leaving_from` set).
     *
     * @return Builder<FeeChargeAdjustment>
     */
    public static function marks(): Builder
    {
        return Outstanding::inForce()->where('fee_charge_adjustments.kind', AdjustmentKind::Cancellation)->whereNotNull('fee_charge_adjustments.leaving_from');
    }

    /**
     * The month the student came back: with the day they left ($leftOn, the settlement's mark keeps it: re-review N10),
     * the first placement that starts after it; without (marks written before it was kept), the gap rule.
     *
     * @param  Collection<int, EnrolmentPlacement>  $placements  one enrolment's
     */
    public static function returnMonth(Collection $placements, ?CarbonImmutable $leftOn = null): ?CarbonImmutable
    {
        $sorted = $placements->sortBy(fn (EnrolmentPlacement $placement): string => $placement->starts_on->toDateString())->values();
        if ($leftOn !== null) {
            $after = $sorted->first(fn (EnrolmentPlacement $placement): bool => $placement->starts_on->toDateString() > $leftOn->toDateString());

            return $after === null ? null : CalendarDay::of(CarbonImmutable::parse($after->starts_on->toDateString()))->startOfMonth();
        }
        $back = null;
        foreach ($sorted as $index => $placement) {
            $before = $sorted->get($index - 1);
            if ($before instanceof EnrolmentPlacement && $before->ends_on !== null && $placement->starts_on->toDateString() > $before->ends_on->copy()->addDay()->toDateString()) {
                $back = $placement;
            }
        }
        $back ??= $sorted->first(fn (EnrolmentPlacement $placement): bool => $placement->ends_on === null);

        return $back === null ? null : CalendarDay::of(CarbonImmutable::parse($back->starts_on->toDateString()))->startOfMonth();
    }
}
