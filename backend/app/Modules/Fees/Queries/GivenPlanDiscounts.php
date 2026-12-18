<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The plan discounts given and taken back over a range (pilot plan F2.4, R48: the after-the-fact control on a discount
 * that nobody approves), for the "Plan discounts given" report. A discount is listed on its own day and its take-back
 * (the reversing row) on the take-back's day, signed below nothing, so a month's rows sum to that month's P23 net of
 * its reversals and a past month's report never changes (final review B, M1). Each with its student, the class of its
 * charge's enrolment, the charge, the discount, the offer's last day, and the payment that completed it (for a
 * discount still in force).
 *
 * No row links a discount to a payment, so "the payment that completed it" is read (R191): of the payments received
 * on or before the offer's last day with an allocation in force on the charge (the in-time money the discount stands
 * on), the one entered last (its `recorded_at`, then its id). In-time money is never placed past the net price, so the
 * discount was given when the last of it was entered: if that was after the last day, a received-on date typed
 * afterwards is what gave the discount.
 */
final class GivenPlanDiscounts
{
    /**
     * In the order of the discount's day, then the student's name, then the charge.
     *
     * @return list<array{name: string, class: string, charge: string, amount: Money, givenOn: CarbonImmutable, by: CarbonImmutable, takenBack: bool, receipt: string|null, receivedOn: CarbonImmutable|null, recordedAt: CarbonImmutable|null, enteredBy: string|null}>
     */
    public static function between(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $given = FeeChargeAdjustment::query()->where('fee_charge_adjustments.kind', AdjustmentKind::PlanDiscount->value)
            ->whereBetween('fee_charge_adjustments.effective_on', [$from->toDateString(), $to->toDateString()])
            ->join('fee_charges as c', 'c.id', '=', 'fee_charge_adjustments.fee_charge_id')
            ->join('students as s', 's.id', '=', 'c.student_id')
            ->join('enrolments as e', 'e.id', '=', 'c.enrolment_id')
            ->join('classes as k', 'k.id', '=', 'e.class_id')
            ->select('fee_charge_adjustments.amount', 'fee_charge_adjustments.effective_on', 'fee_charge_adjustments.reverses_adjustment_id', 'c.id as charge_id', 'c.description', 'c.plan_discount_by', 'k.name as class')
            ->selectRaw("concat_ws(' ', s.first_name, s.last_name) as name")
            ->orderBy('fee_charge_adjustments.effective_on')->orderBy('s.first_name')->orderBy('s.last_name')->orderBy('c.id')->orderBy('fee_charge_adjustments.id')
            ->toBase()->get();
        if ($given->isEmpty()) {
            return [];
        }

        $completing = [];
        $payments = DB::query()->fromSub(
            Outstanding::allocationsInForce()->whereIn('fee_allocations.fee_charge_id', $given->pluck('charge_id')->unique()->values()->all())
                ->join('fee_payment_lines as l', 'l.id', '=', 'fee_allocations.fee_payment_line_id')
                ->join('fee_payments as p', 'p.id', '=', 'l.fee_payment_id')
                ->join('fee_charges as c', 'c.id', '=', 'fee_allocations.fee_charge_id')
                ->leftJoin('users as u', 'u.id', '=', 'p.recorded_by_user_id')
                ->whereColumn('p.received_on', '<=', 'c.plan_discount_by')
                ->selectRaw('distinct on (fee_allocations.fee_charge_id) fee_allocations.fee_charge_id, p.receipt_no, p.received_on, p.recorded_at, u.display_name')
                ->orderBy('fee_allocations.fee_charge_id')->orderByDesc('p.recorded_at')->orderByDesc('p.id')->toBase(),
            'x',
        )->get();
        foreach ($payments as $row) {
            /** @var object{fee_charge_id: string, receipt_no: string|null, received_on: string, recorded_at: string, display_name: string|null} $row */
            $completing[$row->fee_charge_id] = $row;
        }

        $rows = [];
        foreach ($given as $row) {
            /** @var object{amount: int|string, effective_on: string, reverses_adjustment_id: string|null, charge_id: string, description: string, plan_discount_by: string, class: string, name: string} $row */
            $takenBack = $row->reverses_adjustment_id !== null;
            // The payment that completed it: only a discount in force still stands on in-time money.
            $payment = $takenBack ? null : ($completing[$row->charge_id] ?? null);
            $amount = Money::chhetrum((int) $row->amount);
            $rows[] = [
                'name' => $row->name,
                'class' => $row->class,
                'charge' => $row->description,
                'amount' => $takenBack ? Money::zero()->minusAllowingNegative($amount) : $amount,
                'givenOn' => CarbonImmutable::parse($row->effective_on),
                'by' => CarbonImmutable::parse($row->plan_discount_by),
                'takenBack' => $takenBack,
                'receipt' => $payment?->receipt_no,
                'receivedOn' => $payment === null ? null : CarbonImmutable::parse($payment->received_on),
                'recordedAt' => $payment === null ? null : CarbonImmutable::parse($payment->recorded_at),
                'enteredBy' => $payment?->display_name,
            ];
        }

        return $rows;
    }
}
