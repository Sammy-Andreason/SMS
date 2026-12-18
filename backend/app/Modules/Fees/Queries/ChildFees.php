<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Http\ProblemCodes;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * One child's fees as their parent sees them in the app (P7 to P9), in the current school.
 *
 * The dues are the current academic year's charges (by the charge's enrolment, so January and February belong to the
 * year that began the March before, as on fee status) and any other charge still owed. Each shows what was charged
 * less its cancellations in force (a charge cancelled in full is left out), what is paid (its allocations in force)
 * and what is owed (Outstanding's statement, so concessions and write-offs in force are off it too), with one of four
 * status words: paid (nothing owed), overdue (owed, and its due day plus `fees.grace_days` is before today: D4, as
 * fee status and ChargeStatus count it), part paid (owed, some paid, not yet overdue), else due. A charge owed at full
 * price while its plan discount can still be earned carries the offer (PlanDiscountOffers; pilot plan F2.4, ruling
 * C-10), else null.
 */
final class ChildFees
{
    /**
     * @return list<array{charge_id: string, description: string, head: string, amount: Money, paid: Money, owed: Money, due_on: CarbonImmutable, status: 'paid'|'due'|'part_paid'|'overdue', discount: array{amount: Money, by: CarbonImmutable, text: string}|null}>
     */
    public static function dues(Student $student, CarbonImmutable $today): array
    {
        $yearId = AcademicYear::current()?->id;
        $grace = app(Settings::class)->int('fees.grace_days');
        $charges = FeeCharge::query()->select('fee_charges.id')->where('fee_charges.student_id', $student->id);

        $rows = DB::query()->fromSub(
            Outstanding::chargeFigures($charges)
                ->join('fee_heads', 'fee_heads.id', '=', 'fee_charges.fee_head_id')
                ->join('enrolments', 'enrolments.id', '=', 'fee_charges.enrolment_id')
                ->addSelect('fee_charges.id', 'fee_charges.amount', 'fee_charges.due_on', 'fee_charges.description', 'fee_heads.name as head', 'fee_heads.position', 'enrolments.academic_year_id'),
            'f',
        )
            ->whereRaw('f.amount - f.cancelled > 0')
            ->where(fn (QueryBuilder $shown) => $shown->where('f.owed', '>', 0)->when($yearId, fn (QueryBuilder $thisYear, string $id) => $thisYear->orWhere('f.academic_year_id', $id)))
            ->orderBy('f.due_on')->orderBy('f.position')->orderBy('f.id')
            ->get();

        $offers = PlanDiscountOffers::live([$student->id], $today);
        $dues = [];
        foreach ($rows as $row) {
            /** @var object{id: string, amount: int|string, cancelled: int|string, allocated: int|string, owed: int|string, due_on: string, description: string, head: string} $row */
            $paid = Money::chhetrum((int) $row->allocated);
            $owed = Money::chhetrum((int) $row->owed);
            $dueOn = CarbonImmutable::parse($row->due_on);
            $dues[] = [
                'charge_id' => $row->id,
                'description' => $row->description,
                'head' => $row->head,
                // The casts are for the type alone: amount is a bigint, read as an int; cancelled is a sum, read as a
                // whole-number string, which PHP subtracts as an int all the same.
                'amount' => Money::chhetrum((int) $row->amount - (int) $row->cancelled), // @pest-mutate-ignore: RemoveIntegerCast
                'paid' => $paid,
                'owed' => $owed,
                'due_on' => $dueOn,
                'status' => match (true) {
                    ! $owed->isPositive() => 'paid',
                    // Calendar days: the hour of $today never moves a charge into overdue.
                    $dueOn->addDays($grace)->toDateString() < $today->toDateString() => 'overdue',
                    $paid->isPositive() => 'part_paid',
                    default => 'due',
                },
                // Owed at full price while its plan discount can still be earned (pilot plan F2.4, ruling C-10).
                'discount' => isset($offers[$row->id]) ? ['amount' => $offers[$row->id]['offer'], 'by' => $offers[$row->id]['by'], 'text' => PlanDiscountOffers::text($offers[$row->id]['offer'], $offers[$row->id]['by'])] : null,
            ];
        }

        return $dues;
    }

    /**
     * The dues summed: what is owed, what of it is overdue, what is paid on them, and the advance the child may still
     * use (Outstanding::usableAdvance). $dues are dues() already read for the same child and day, when the caller has them.
     *
     * @param  list<array{charge_id: string, description: string, head: string, amount: Money, paid: Money, owed: Money, due_on: CarbonImmutable, status: string, discount: array{amount: Money, by: CarbonImmutable, text: string}|null}>|null  $dues
     * @return array{owed: Money, overdue: Money, paid: Money, advance: Money}
     */
    public static function summary(Student $student, CarbonImmutable $today, ?array $dues = null): array
    {
        $dues ??= self::dues($student, $today);
        $overdue = array_filter($dues, fn (array $due): bool => $due['status'] === 'overdue');

        return [
            'owed' => Money::sum(array_column($dues, 'owed')),
            'overdue' => Money::sum(array_column($overdue, 'owed')),
            'paid' => Money::sum(array_column($dues, 'paid')),
            'advance' => Outstanding::usableAdvance([$student->id])[$student->id] ?? Money::zero(),
        ];
    }

    /**
     * The child's lines of payments of money received, voided ones included, each with its payment and that payment's
     * lines loaded (who else it covers). Left out, as having no receipt: an opening credit (no money these books
     * received) and a payment from the security deposit (ruling C-16, until the owner answers whether the app lists
     * it). The caller orders it.
     *
     * @return Builder<FeePaymentLine>
     */
    public static function paymentLines(Student $student): Builder
    {
        return FeePaymentLine::query()->where('fee_payment_lines.student_id', $student->id)
            ->whereHas('payment', fn (Builder $payment) => $payment->whereNotIn('method', PaymentMethod::notReceived()))
            ->with('payment.lines');
    }

    /**
     * Why the app may not give this payment's receipt to a parent whose current children are $myChildIds, or null when
     * it may: a voided payment has no receipt in the app (no VOID copy), and a receipt that names a child not theirs
     * would tell them about another family (P9; Review Focus 1).
     *
     * @param  list<string>  $myChildIds
     */
    public static function receiptBlocker(FeePayment $payment, array $myChildIds): ?string
    {
        if ($payment->voided_at !== null) {
            return ProblemCodes::FEES_RECEIPT_VOIDED;
        }

        return $payment->lines->every(fn (FeePaymentLine $line): bool => in_array($line->student_id, $myChildIds, true))
            ? null
            : ProblemCodes::FEES_RECEIPT_SHARED;
    }

    /**
     * The students linked now (a link not ended) to any of $guardianIds: a parent's children for these routes.
     *
     * @param  list<string>  $guardianIds
     * @return list<string>
     */
    public static function childrenOf(array $guardianIds): array
    {
        if ($guardianIds === []) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = GuardianStudent::query()->current()->whereIn('guardian_id', $guardianIds)->distinct()->orderBy('student_id')->pluck('student_id')->all();

        return $ids;
    }
}
