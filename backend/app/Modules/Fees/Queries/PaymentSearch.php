<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Calculation\BankRefKey;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\People\Models\Student;
use App\Platform\Database\Like;
use Illuminate\Database\Eloquent\Builder;

/**
 * The payments list's search (design 7.1): by receipt number, by journal (or cheque) number, compared as the
 * duplicate check compares it (BankRefKey, so `mb 1001` finds `MB-1001`), or by a student of the payment, by
 * admission number or name (Student::matching, as the payment form finds them). Subqueries only, no joins, so the
 * list's cursor paging over fee_payments holds.
 */
final class PaymentSearch
{
    /** @param  Builder<FeePayment>  $payments */
    public static function apply(Builder $payments, string $typed): void
    {
        $term = Like::term($typed);
        if ($term === '') {
            return;
        }

        $payments->where(function (Builder $either) use ($term): void {
            $either->where('fee_payments.receipt_no', 'ilike', Like::containing($term));
            $key = BankRefKey::normalise($term);
            if ($key !== '') {
                $either->orWhere('fee_payments.bank_ref_key', $key);
            }
            $either->orWhereIn('fee_payments.id', FeePaymentLine::query()->select('fee_payment_id')
                ->whereIn('student_id', Student::query()->select('students.id')->matching($term)));
        });
    }
}
