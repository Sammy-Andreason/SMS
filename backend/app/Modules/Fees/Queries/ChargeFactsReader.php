<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\Calculation\Input\InForceAdjustment;
use App\Modules\Fees\Calculation\Input\InForceAllocation;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeClassAcceptance;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\RefundStatus;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * One charge as it is now, for cancelling or writing it off (C10a), read under the caller's fee enrolment locks:
 * its adjustments in force (in the order made), its allocations in force (newest first: the order a cancellation
 * releases them in), the concessions its concession adjustments applied, and the school's rounding (facts()); and
 * its request still waiting, if any (openRequest()); and each concession as it was issued on it (issuedConcessions(),
 * for a re-issue).
 */
final class ChargeFactsReader
{
    public static function facts(FeeCharge $charge): ChargeFacts
    {
        return self::factsOf([$charge])[$charge->id];
    }

    /**
     * facts() for each of $charges (already loaded), by charge id, in a fixed number of reads however many there are
     * (C12: a student's charges with their status words).
     *
     * @param  iterable<FeeCharge>  $charges
     * @return array<string, ChargeFacts>
     */
    public static function factsOf(iterable $charges): array
    {
        $byId = [];
        foreach ($charges as $charge) {
            $byId[$charge->id] = $charge;
        }
        if ($byId === []) {
            return [];
        }
        $ids = array_keys($byId);
        /** @var list<FeeChargeAdjustment> $inForce */
        $inForce = array_values(Outstanding::inForce()->whereIn('fee_charge_adjustments.fee_charge_id', $ids)->orderBy('fee_charge_adjustments.id')->get()->all());
        $adjustments = [];
        $concessionIds = [];
        foreach ($inForce as $row) {
            $adjustments[$row->fee_charge_id][] = $row;
            if ($row->kind === AdjustmentKind::Concession && $row->fee_concession_id !== null) {
                $concessionIds[$row->fee_concession_id] = $row->fee_concession_id;
            }
        }
        $allocations = [];
        foreach (Outstanding::allocationsInForce()->whereIn('fee_allocations.fee_charge_id', $ids)->orderByDesc('fee_allocations.id')->get() as $row) {
            $allocations[$row->fee_charge_id][] = new InForceAllocation($row->id, $row->amount);
        }

        $releasedHeld = self::releasedHeld($ids);

        $concessions = [];
        foreach ($concessionIds === [] ? [] : FeeConcession::query()->whereIn('id', array_values($concessionIds))->get() as $concession) {
            $concessions[$concession->id] = new FeeConcessionFacts($concession->id, $concession->fee_head_id, $concession->method, $concession->rate, $concession->amount, $concession->from_month, $concession->to_month);
        }
        $rounding = RoundingMode::from(app(Settings::class)->string('fees.rounding'));
        $spread = self::correctionMonths($inForce);

        $facts = [];
        foreach ($byId as $id => $charge) {
            $own = $adjustments[$id] ?? [];
            $mine = [];
            foreach ($own as $row) {
                if ($row->kind === AdjustmentKind::Concession && $row->fee_concession_id !== null) {
                    $mine[$row->fee_concession_id] = $concessions[$row->fee_concession_id];
                }
            }
            $facts[$id] = new ChargeFacts(
                $charge->fee_head_id,
                $charge->basis,
                $charge->amount,
                $charge->months,
                $charge->covers_from,
                $charge->covers_to,
                $charge->issued_on,
                $charge->due_on,
                array_map(fn (FeeChargeAdjustment $row): InForceAdjustment => new InForceAdjustment($row->id, $row->kind, $row->amount, $row->fee_concession_id, $row->leaving_to, $row->months_from ?? $spread[$row->id] ?? null, $row->leaving_from), $own),
                $allocations[$id] ?? [],
                $mine,
                $rounding,
                $releasedHeld[$id] ?? null,
            );
        }

        return $facts;
    }

    /**
     * Of each of $ids, the money paid on it and released to advance (its releasing rows, of payments not voided) that
     * the student still holds: no more than the advance the books hold for them now (what a refund paid out, or an
     * application to another charge, took is no longer held). Fees F1: LeaverSettlement::away() counts it as paid. A
     * student's advance is counted whole against each of their charges, so it never offers more than is safe.
     *
     * @param  list<string>  $ids
     * @return array<string, Money> by charge id, those with nothing held left out
     */
    private static function releasedHeld(array $ids): array
    {
        $released = FeeAllocation::query()->whereIn('fee_allocations.fee_charge_id', $ids)->whereNotNull('fee_allocations.releases_allocation_id')
            ->join('fee_payment_lines', 'fee_payment_lines.id', '=', 'fee_allocations.fee_payment_line_id')
            ->join('fee_payments', 'fee_payments.id', '=', 'fee_payment_lines.fee_payment_id')->whereNull('fee_payments.voided_at')
            ->groupBy('fee_allocations.fee_charge_id', 'fee_payment_lines.student_id')
            ->selectRaw('fee_allocations.fee_charge_id, fee_payment_lines.student_id, sum(fee_allocations.amount)::bigint as amount')->toBase()->get();
        if ($released->isEmpty()) {
            return [];
        }
        $held = [];
        foreach (Outstanding::advanceByStudent(RefundStatus::booked())->whereIn('fee_payment_lines.student_id', $released->pluck('student_id')->all())->toBase()->get() as $row) {
            /** @var object{student_id: string, amount: int|string} $row */
            $held[$row->student_id] = (int) $row->amount;
        }
        $byCharge = [];
        foreach ($released as $row) {
            /** @var object{fee_charge_id: string, student_id: string, amount: int|string} $row */
            $amount = Money::chhetrum((int) $row->amount)->min(Money::chhetrum(max(0, $held[$row->student_id] ?? 0)));
            if ($amount->isPositive()) {
                $byCharge[$row->fee_charge_id] = $amount;
            }
        }

        return $byCharge;
    }

    /**
     * The first month a cheaper price correction's cancellation took, by adjustment id (C11 re-review Q2): the
     * correction keeps it (fee_class_acceptances.months_from), naming the adjustment made at once or the request
     * approved into it; the adjustment itself is by amount.
     *
     * @param  list<FeeChargeAdjustment>  $adjustments
     * @return array<string, CarbonImmutable>
     */
    private static function correctionMonths(array $adjustments): array
    {
        $cancellations = array_values(array_filter($adjustments, fn (FeeChargeAdjustment $row): bool => $row->kind === AdjustmentKind::Cancellation && $row->months_from === null));
        if ($cancellations === []) {
            return [];
        }
        $byRequest = [];
        foreach ($cancellations as $row) {
            if ($row->fee_adjustment_request_id !== null) {
                $byRequest[$row->fee_adjustment_request_id] = $row->id;
            }
        }
        $corrections = FeeClassAcceptance::query()->where('corrected', true)->whereNotNull('months_from')
            ->where(fn (Builder $rows) => $rows->whereIn('fee_charge_adjustment_id', array_map(fn (FeeChargeAdjustment $row): string => $row->id, $cancellations))
                ->orWhereIn('fee_adjustment_request_id', array_keys($byRequest)))
            ->get(['fee_charge_adjustment_id', 'fee_adjustment_request_id', 'months_from']);

        $months = [];
        foreach ($corrections as $correction) {
            $id = $correction->fee_charge_adjustment_id ?? $byRequest[(string) $correction->fee_adjustment_request_id] ?? null;
            if ($id !== null && $correction->months_from !== null) {
                $months[$id] = CarbonImmutable::parse($correction->months_from->toDateString());
            }
        }

        return $months;
    }

    /**
     * Each concession the charge was given, as it was issued on it: the amount of its first concession adjustment
     * (dues generation's, before any cancellation wrote it again), by concession id; reversed ones too. What a
     * re-issue gives back (LeaverSettlement::reissue(), review M9: not the concession as it is now).
     *
     * @return array<string, Money>
     */
    public static function issuedConcessions(FeeCharge $charge): array
    {
        $issued = [];
        foreach (FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::Concession)->whereNull('reverses_adjustment_id')->orderBy('id')->get() as $adjustment) {
            $issued[(string) $adjustment->fee_concession_id] ??= $adjustment->amount;
        }

        return $issued;
    }

    /** The charge's request still waiting for a decision (at most one), or null. */
    public static function openRequest(FeeCharge $charge): ?FeeAdjustmentRequest
    {
        return FeeAdjustmentRequest::query()->where('fee_charge_id', $charge->id)->where('status', AdjustmentRequestStatus::Submitted)->first();
    }
}
