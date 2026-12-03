<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Modules\People\Models\Student;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * The reads of student opening balances (C15): the students a sheet names, whether students have their opening entry
 * already, and the entries made, for the screen.
 */
final class OpeningBalances
{
    /**
     * The school's students with $numbers (blanks left out), by admission number.
     *
     * @param  list<string>  $numbers
     * @return array<string, string> admission number => student id
     */
    public static function studentsByAdmissionNo(array $numbers): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique(array_filter($numbers, fn (string $number): bool => $number !== ''))), 500) as $chunk) {
            foreach (Student::query()->whereIn('admission_no', $chunk)->get(['id', 'admission_no']) as $student) {
                $found[$student->admission_no] = $student->id;
            }
        }

        return $found;
    }

    /** Whether the student has their opening entry (enteredAmong()). */
    public static function entered(string $studentId): bool
    {
        return self::enteredAmong([$studentId]) !== [];
    }

    /**
     * Those of $studentIds with their opening entry: an opening charge not cancelled in full (its amount above its
     * cancellations in force: review I1, so a wrong one cancelled whole may be entered again; a write-off keeps it),
     * or an opening credit that stands (a voided one may be entered again).
     *
     * @param  list<string>  $studentIds
     * @return array<string, true>
     */
    public static function enteredAmong(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        $cancelled = Outstanding::inForce()->where('fee_charge_adjustments.kind', AdjustmentKind::Cancellation)
            ->whereColumn('fee_charge_adjustments.fee_charge_id', 'fee_charges.id')->selectRaw('coalesce(sum(fee_charge_adjustments.amount), 0)');
        $entered = [];
        foreach (FeeCharge::query()->whereIn('student_id', $studentIds)->where('source', ChargeSource::Opening)->where('amount', '>', $cancelled->toBase())->get(['student_id']) as $charge) {
            $entered[$charge->student_id] = true;
        }
        foreach (FeePaymentLine::query()->whereIn('student_id', $studentIds)->whereIn('fee_payment_id', FeePayment::query()->select('id')
            ->where('method', PaymentMethod::Opening)->whereNull('voided_at'))->get(['student_id']) as $line) {
            $entered[$line->student_id] = true;
        }

        return $entered;
    }

    /**
     * The opening entries made, newest first, at most $limit: what, for whom, how much, due when (arrears) or under
     * which number (a credit, with its payment's id: its page is where it is voided), and whether it no longer
     * stands (a charge cancelled in full, a credit voided: re-review R3).
     *
     * @return list<array{kind: string, student: string, admission_no: string, amount: Money, due_on: CarbonImmutable|null, number: string|null, payment_id: string|null, voided: bool, cancelled: bool}>
     */
    public static function entries(int $limit): array
    {
        $entries = [];
        $cancelled = Outstanding::inForce()->where('fee_charge_adjustments.kind', AdjustmentKind::Cancellation)
            ->whereColumn('fee_charge_adjustments.fee_charge_id', 'fee_charges.id')->selectRaw('coalesce(sum(fee_charge_adjustments.amount), 0)');
        foreach (FeeCharge::query()->where('source', ChargeSource::Opening)->with('student:id,first_name,last_name,admission_no')
            ->select('fee_charges.*')->selectSub($cancelled->toBase(), 'cancelled_amount')->orderByDesc('id')->limit($limit)->get() as $charge) {
            $entries[$charge->id] = ['kind' => 'arrears', 'student' => $charge->student->fullName(), 'admission_no' => $charge->student->admission_no, 'amount' => $charge->amount,
                'due_on' => $charge->due_on, 'number' => null, 'payment_id' => null, 'voided' => false, 'cancelled' => self::cancelledInFull($charge)];
        }
        foreach (FeePaymentLine::query()->whereIn('fee_payment_id', FeePayment::query()->select('id')->where('method', PaymentMethod::Opening))
            ->with(['student:id,first_name,last_name,admission_no', 'payment'])->orderByDesc('id')->limit($limit)->get() as $line) {
            $entries[$line->id] = ['kind' => 'credit', 'student' => $line->student->fullName(), 'admission_no' => $line->student->admission_no, 'amount' => $line->amount,
                'due_on' => null, 'number' => $line->payment->receipt_no, 'payment_id' => $line->fee_payment_id, 'voided' => $line->payment->voided_at !== null, 'cancelled' => false];
        }
        krsort($entries);

        return array_values(array_slice($entries, 0, $limit));
    }

    /** Whether the charge, read with its `cancelled_amount`, has nothing left that is not cancelled. */
    private static function cancelledInFull(FeeCharge $charge): bool
    {
        $cancelled = $charge->getAttribute('cancelled_amount');

        return is_numeric($cancelled) && ! $charge->amount->minusAllowingNegative(Money::chhetrum((int) $cancelled))->isPositive();
    }
}
